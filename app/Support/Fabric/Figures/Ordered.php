<?php

namespace App\Support\Fabric\Figures;

use App\Models\User;
use App\Support\Fabric\Contracts\KnowsFigures;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Lineage\FigureReference;
use App\Support\Fabric\Lineage\FigureTold;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\SalesFacts;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «المطلوب في المتاجر»: ما طلبه العملاءُ في المتاجر المتصلة، بيوم الطلب. مطلوبٌ، لا مفوترٌ ولا مقبوض، فلا يُجمع مع
 * أيٍّ منهما. وكلُّ مصدرٍ وحدَه بعملته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Metrics/OfSelling.php (`store_sales` و`store_order_count`)
 */
final class Ordered implements KnowsFigures
{
    public const ID = 'stores.ordered';

    private const DATASET = 'orders';

    /** ما أُلغي أو فشل لم يُطلب */
    private const NOT_SOLD = ['cancelled', 'failed'];

    public function __construct(private readonly TellsHowFarASourceGoes $reach) {}

    public static function definition(): MetricDefinition
    {
        return new MetricDefinition(self::ID, 'المطلوب في المتاجر',
            'ما يستحق على العملاء عن طلبات المتاجر المتصلة بيوم الطلب: بعد التخفيض، ومعه التوصيل والضريبة. بلا الملغى والفاشل والتجريبي. مطلوبٌ، ولا يعني ذلك أنه فُوتر أو دُفع.',
            'money', true, [], 'fin', ['source'], 'طلبات المتاجر');
    }

    /**
     * ما قاله كلُّ مصدرٍ في هذه الأيّام. ومصدرٌ قال طلباتٍ من قبلُ ولم يقل هنا شيئاً يُذكر بصفره.
     *
     * @return list<Voice>|null  null = لا يقرأ هذا الحسابُ مبيعاتِ هذه الشركة
     */
    public function read(User $reader, string $company, Span $days, ?string $source = null): ?array
    {
        if (FactScope::companies('selling', $reader, [$company]) === []) return null;

        $sources = DB::table('connect_sources as s')->join('connect_accounts as a', 'a.id', '=', 's.connect_account_id')->where('s.company_id', $company)
            ->when($source !== null, fn (Builder $q) => $q->where('s.id', $source))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('fabric_turns as t')->whereColumn('t.connect_source_id', 's.id')->where('t.dataset', self::DATASET))
            ->orderBy('s.name')->orderBy('s.id')->get(['s.id', 's.name', 'a.provider']);
        if ($sources->isEmpty()) return [];

        $told = $this->orders($reader, $company, $days, $source)->groupBy('fabric_orders.connect_source_id', 'fabric_orders.currency')->orderBy('fabric_orders.currency')
            ->selectRaw('fabric_orders.connect_source_id as source, fabric_orders.currency as currency, count(*) as orders, max(fabric_orders.taken_at) as taken_at, sum(' . SalesFacts::summable('fabric_orders.total') . ') as total')
            ->get()->groupBy('source');
        $reach = $this->reach->of($company, $sources->pluck('id')->all(), self::DATASET);

        return $sources->map(static function (\stdClass $one) use ($told, $reach): Voice {
            $its = $told->get($one->id, collect());

            return new Voice((string) $one->id, (string) $one->name, (string) $one->provider, self::DATASET, (int) $its->sum('orders'),
                $its->map(static fn (\stdClass $in): Money => Money::of(SalesFacts::exact($in->total), (string) $in->currency))->values()->all(),
                $its->isEmpty() ? null : CarbonImmutable::parse((string) $its->max('taken_at'), 'UTC'), $reach[$one->id]);
        })->values()->all();
    }

    public function told(FigureReference $of, User $reader): ?FigureTold
    {
        if ($of->figure !== self::ID || ($voices = $this->read($reader, $of->company, $of->days, $of->source)) === null || ($of->source !== null && $voices === [])) return null;

        return new FigureTold(self::definition(), $voices, function (int $page, int $size) use ($of, $reader): array {
            $orders = $this->orders($reader, $of->company, $of->days, $of->source);
            $rows = (clone $orders)->orderByDesc('fabric_orders.on_day')->orderByDesc('fabric_orders.id')->forPage($page, $size)
                ->get(['fabric_orders.fabric_record_id', 'fabric_orders.connect_source_id', 'fabric_orders.key', 'fabric_orders.number', 'fabric_orders.on_day', 'fabric_orders.total', 'fabric_orders.currency', 'fabric_orders.state']);

            return ['all' => $orders->count(), 'rows' => $rows->map(static fn (\stdClass $one): array => [
                'record' => (int) $one->fabric_record_id, 'source' => (string) $one->connect_source_id, 'dataset' => self::DATASET, 'key' => (string) $one->key, 'number' => $one->number,
                'day' => substr((string) $one->on_day, 0, 10), 'amount' => (string) $one->total, 'currency' => (string) $one->currency, 'state' => (string) $one->state,
            ])->all()];
        });
    }

    private function orders(User $reader, string $company, Span $days, ?string $source): Builder
    {
        return FactScope::query(self::DATASET, $reader, [$company])->when($source !== null, fn (Builder $q) => $q->where('fabric_orders.connect_source_id', $source))
            ->whereNotIn('fabric_orders.state', self::NOT_SOLD)->where('fabric_orders.on_day', '>=', $days->from->toDateString())->where('fabric_orders.on_day', '<=', $days->to->toDateString());
    }
}
