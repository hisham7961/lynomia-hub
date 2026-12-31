<?php

namespace App\Support\Fabric\Figures;

use App\Models\User;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\Speaks;
use App\Support\Fabric\Contracts\KnowsFigures;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Keep\Cleared;
use App\Support\Fabric\Lineage\FigureReference;
use App\Support\Fabric\Lineage\FigureTold;
use App\Support\Fabric\Lineage\Together;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\SalesFacts;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * «المطلوب في المتاجر»: ما طلبه العملاءُ في المتاجر المتصلة، بيوم الطلب. مطلوبٌ، لا مفوترٌ ولا مقبوض، فلا يُجمع مع
 * أيٍّ منهما ولا مع أوامر أودو.
 *
 * كلُّ مصدرٍ وحدَه بعملته. ويُجمعون حيث اعتمد المالكُ من يتكلم في كلِّ يومٍ من الأيّام، وكلُّ بيعٍ مرّةً واحدة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Metrics/OfSelling.php (`store_sales` و`store_order_count`)
 */
final class Ordered implements KnowsFigures
{
    public const ID = 'stores.ordered';

    private const DATASET = 'orders';

    /** ما أُلغي أو فشل لم يُطلب */
    public const NOT_SOLD = ['cancelled', 'failed'];

    public function __construct(private readonly TellsHowFarASourceGoes $reach, private readonly Authorities $authorities) {}

    public static function definition(): MetricDefinition
    {
        return new MetricDefinition(self::ID, 'المطلوب في المتاجر',
            'ما يستحق على العملاء عن طلبات المتاجر المتصلة بيوم الطلب: بعد التخفيض، ومعه التوصيل والضريبة. بلا الملغى والفاشل والتجريبي. مطلوبٌ، ولا يعني ذلك أنه فُوتر أو دُفع.',
            'money', true, [], 'fin', ['source'], 'طلبات المتاجر');
    }

    /** شركاتٌ لها مصدرٌ يقول طلبات، ممّا يقرأ هذا الحسابُ مبيعاتِها @return list<string> */
    public static function companies(User $reader): array
    {
        $its = FactScope::companies('selling', $reader);

        return $its === [] ? [] : array_values(array_filter($its, static fn (string $company): bool => Authorities::telling($company, Facts::ORDERED) !== []));
    }

    /**
     * ما قاله كلُّ مصدرٍ في هذه الأيّام. ومصدرٌ قال طلباتٍ من قبلُ ولم يقل هنا شيئاً يُذكر بصفره.
     *
     * @return list<Voice>|null  null = لا يقرأ هذا الحسابُ مبيعاتِ هذه الشركة
     */
    public function read(User $reader, string $company, Span $days, ?string $source = null): ?array
    {
        if (FactScope::companies('selling', $reader, [$company]) === []) return null;

        $sources = array_filter(Authorities::telling($company, Facts::ORDERED), static fn (array $one): bool => $source === null || $one['id'] === $source);
        if ($sources === []) return [];

        $hasBooks = MirrorScope::sources($reader, [$company])->isNotEmpty();
        $told = $this->orders($reader, $company, $days, $source)->groupBy('fabric_orders.connect_source_id', 'fabric_orders.currency')->orderBy('fabric_orders.currency')
            ->selectRaw('fabric_orders.connect_source_id as source, fabric_orders.currency as currency, count(*) as orders, max(fabric_orders.taken_at) as taken_at, sum(' . SalesFacts::summable('fabric_orders.total') . ') as total, '
                . ($hasBooks ? 'sum(case when ' . CountedOnce::isInBooks() . ' then 1 else 0 end)' : 'null') . ' as booked')
            ->get()->groupBy('source');
        $reach = Cleared::on($company, self::DATASET, $this->reach->of($company, array_keys($sources), self::DATASET));
        $parts = $this->authorities->within($company, Facts::ORDERED, $days);

        return array_values(array_map(static function (array $one) use ($told, $reach, $parts, $hasBooks): Voice {
            $its = $told->get($one['id'], collect());
            $speaks = array_filter($parts, static fn (Speaks $part): bool => in_array($one['id'], $part->sources, true));
            $isAnybody = array_filter($parts, static fn (Speaks $part): bool => $part->isAnybody()) !== [];
            $decided = max(array_map(static fn (Speaks $part): string => (string) $part->at, $parts));

            return new Voice($one['id'], $one['name'], $one['provider'], self::DATASET, (int) $its->sum('orders'),
                $its->map(static fn (\stdClass $in): Money => Money::of(SalesFacts::exact($in->total), (string) $in->currency))->values()->all(),
                $its->isEmpty() ? null : CarbonImmutable::parse((string) $its->max('taken_at'), 'UTC'), $reach[$one['id']],
                $speaks === [] ? ($isAnybody ? Voice::BESIDE : Voice::ALONE) : (count($speaks) === count($parts) ? Voice::SPEAKS : Voice::PARTLY),
                $hasBooks ? (int) $its->sum('booked') : null, $speaks === [] && $decided !== '' && $one['since'] !== null && $one['since'] > substr($decided, 0, 10), $one['until']);
        }, $sources));
    }

    /**
     * مجموعُ ما قاله المعتمدون، وكلُّ بيعٍ مرّة. بلا متكلمٍ ليومٍ من الأيّام لا مجموع.
     *
     * @param  ?Speaks  $asIf  وقرارٌ لم يُكتب بعد: كم يصير به
     */
    public function together(User $reader, string $company, Span $days, ?Speaks $asIf = null): Together
    {
        $parts = $this->authorities->within($company, Facts::ORDERED, $days, $asIf);
        $silent = array_filter($parts, static fn (Speaks $one): bool => ! $one->isAnybody());
        if ($silent !== []) return new Together(count($silent) === count($parts) ? Together::NOBODY : Together::SOME_DAYS, $parts);

        $all = $this->authorities->over($company, Facts::ORDERED, $asIf);
        $orders = CountedOnce::each($this->orders($reader, $company, $days, null), $all);
        $told = (clone $orders)->groupBy('fabric_orders.currency')->orderBy('fabric_orders.currency')
            ->selectRaw('fabric_orders.currency as currency, count(*) as orders, sum(' . SalesFacts::summable('fabric_orders.total') . ') as total')->get();
        $counted = (int) $told->sum('orders');

        return new Together(Together::TOLD, $parts, $told->map(static fn (\stdClass $in): Money => Money::of(SalesFacts::exact($in->total), (string) $in->currency))->values()->all(), $counted,
            CountedOnce::approved($this->orders($reader, $company, $days, null), $all)->count() - CountedOnce::approved(clone $orders, $all)->count(), CountedOnce::asked(clone $orders, $all)->count());
    }

    public function told(FigureReference $of, User $reader): ?FigureTold
    {
        if ($of->figure !== self::ID || ($voices = $this->read($reader, $of->company, $of->days, $of->source)) === null || ($of->source !== null && $voices === [])) return null;
        $together = $of->source !== null ? null : $this->together($reader, $of->company, $of->days);

        return new FigureTold(self::definition(), $voices, function (int $page, int $size) use ($of, $reader, $together): array {
            $orders = $this->orders($reader, $of->company, $of->days, $of->source);
            // سجلّاتُ المجموع هي ما جُمع، لا كلُّ ما قيل
            if ($together?->state === Together::TOLD) $orders = CountedOnce::each($orders, $this->authorities->over($of->company, Facts::ORDERED));
            $rows = (clone $orders)->orderByDesc('fabric_orders.on_day')->orderByDesc('fabric_orders.id')->forPage($page, $size)
                ->get(['fabric_orders.fabric_record_id', 'fabric_orders.connect_source_id', 'fabric_orders.key', 'fabric_orders.number', 'fabric_orders.on_day', 'fabric_orders.total', 'fabric_orders.currency', 'fabric_orders.state']);

            return ['all' => $orders->count(), 'rows' => $rows->map(static fn (\stdClass $one): array => [
                'record' => (int) $one->fabric_record_id, 'source' => (string) $one->connect_source_id, 'dataset' => self::DATASET, 'key' => (string) $one->key, 'number' => $one->number,
                'day' => substr((string) $one->on_day, 0, 10), 'amount' => (string) $one->total, 'currency' => (string) $one->currency, 'state' => (string) $one->state,
            ])->all()];
        }, $together);
    }

    private function orders(User $reader, string $company, Span $days, ?string $source): Builder
    {
        return FactScope::query(self::DATASET, $reader, [$company])->when($source !== null, fn (Builder $q) => $q->where('fabric_orders.connect_source_id', $source))
            ->whereNotIn('fabric_orders.state', self::NOT_SOLD)->where('fabric_orders.on_day', '>=', $days->from->toDateString())->where('fabric_orders.on_day', '<=', $days->to->toDateString());
    }
}
