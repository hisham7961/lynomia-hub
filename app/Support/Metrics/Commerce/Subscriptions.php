<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **اشتراكاتُ أودو** — من أوامر البيع التي يعلّمها أودو اشتراكاً. والمبلغُ «اشتراكات أودو شهرياً»: ما يحسبه أودو
 * على كلِّ اشتراكٍ جارٍ. هو غيرُ «الإيراد المتكرر» القائم في Hub (من سجلّ الاشتراكات والعقود)، ولا يُجمعان.
 *
 * - الفعّال: الجاري وحدَه (`3_progress`). والموقوفُ مؤقّتاً يُعدّ بسطره ولا يدخل المبلغ.
 * - «بدأ» يشمل ما جُدّد: أودو يفتح لكلِّ تجديدٍ أمراً جديداً، ولا حقلَ مستوردٌ يفرّق بينهما. و«انتهى» ما أُغلق (`6_churn`)
 *   بيوم نهايته، وما أُغلق بلا يومٍ يُقال عددُه.
 * - المبلغُ الشهريُّ ليس مبلغَ الفاتورة القادمة: اشتراكٌ سنويٌّ يُفوتر مرّةً ويُقسَّم هنا على اثني عشر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Business/Subscriptions/{SubscriptionState,SubscriptionMovement,RenewalSchedule}.php
 */
final class Subscriptions
{
    public const NAME = 'اشتراكات أودو شهرياً';
    public const RUNNING = '3_progress';
    public const PAUSED = '4_paused';
    public const RENEWED = '5_renewed';
    public const CLOSED = '6_churn';
    /** نافذةُ «اقترب تجديدُه» */
    public const SOON = 30;
    public const PER_PAGE = 50;

    public const LISTS = ['active' => 'الجارية', 'renewing' => 'تنتهي مدّتُها قريباً', 'overdue' => 'فات موعدُ فاتورتها', 'started' => 'بدأت أو جُدّدت', 'ended' => 'انتهت', 'paused' => 'موقوفةٌ مؤقّتاً'];

    /** @param Collection<int, OdooCompany> $sources */
    private function __construct(private readonly Collection $sources, private readonly bool $names, private readonly Coverage $coverage)
    {
    }

    public static function forReader(?User $u, string $companyId): self
    {
        $s = MirrorScope::sources($u, [$companyId]);

        return new self($s, MirrorScope::seesCustomers($u), Coverage::of($s, ['orders'], MirrorScope::denied($u) === null ? RemovedSource::codeFor($u, $companyId, $s, Unavailable::NO_SOURCE) : Unavailable::NOT_PERMITTED));
    }

    /** آخرُ ثلاثين يوماً مكتملةً: الحركةُ فيها، والمبلغُ الشهريُّ عند آخرها */
    public function summary(): array
    {
        $empty = ['state' => 'ok', 'reason' => null, 'name' => self::NAME, 'currency' => null, 'monthly' => null, 'monthly_reason' => null, 'unpriced' => 0, 'closed_undated' => 0,
            'period' => null, 'soon_until' => null, 'counts' => array_fill_keys(array_keys(self::LISTS), 0)];
        if (! $this->coverage->isOk()) return ['state' => $this->coverage->state, 'reason' => $this->coverage->reason] + $empty;
        if (! $this->all()->exists()) {
            $told = $this->orders()->whereNotNull('d.is_subscription')->exists();

            return ['state' => 'none', 'reason' => $told ? 'لا اشتراكاتَ في أودو لهذه الشركة' : 'قاعدةُ أودو لهذه الشركة لا تعلن اشتراكات: تطبيقُ الاشتراكات غيرُ مثبّتٍ في المصدر، أو لم يُقرأ حقلُه بعد'] + $empty;
        }
        [$from, $to, $soon] = $this->days();
        $empty['counts'] = array_map(fn (string $k) => $this->named($k)->count(), array_combine(array_keys(self::LISTS), array_keys(self::LISTS)));
        $empty['period'] = ['from' => $from, 'to' => $to];
        $empty['soon_until'] = $soon;
        $empty['unpriced'] = $this->named('active')->whereNull('d.recurring_monthly')->count();
        $empty['closed_undated'] = $this->all()->where('d.subscription_state', self::CLOSED)->whereNull('d.ends_day')->count();
        if (($currency = SalesMetrics::currencyOf($this->sources)) === null) return ['monthly_reason' => Unavailable::text(Unavailable::CURRENCY_UNKNOWN)] + $empty;

        $sum = new MoneySum($currency, new CurrencyConverter(new HubExchangeRates()));
        foreach ($this->named('active')->whereNotNull('d.recurring_monthly')->groupBy('d.currency_code')->orderBy('d.currency_code')
            ->selectRaw('d.currency_code as c, sum(' . SalesFacts::summable('d.recurring_monthly') . ') as m')->get() as $r) {
            $sum->add(SalesFacts::exact($r->m), (string) $r->c, $to);   // التزامٌ قائمٌ لا مستندٌ مضى: بسعر آخر يوم
        }

        return ['currency' => $currency, 'monthly' => $sum->isComplete() ? $sum->total()->toString() : null,
            'monthly_reason' => $sum->isComplete() ? null : Unavailable::text(Unavailable::MISSING_EXCHANGE_RATE, $sum->missingInWords())] + $empty;
    }

    /** السجلاتُ خلف كلِّ عدد. اسمُ العميل لمن يراه @throws \InvalidArgumentException */
    public function page(string $list, int $page = 1): ?LengthAwarePaginator
    {
        if (! isset(self::LISTS[$list])) throw new \InvalidArgumentException('قائمةٌ غيرُ معروفة');
        if (! $this->coverage->isOk()) return null;
        $q = $this->named($list);
        $count = (clone $q)->count();
        $by = ['started' => 'd.starts_day', 'ended' => 'd.ends_day', 'renewing' => 'd.ends_day'][$list] ?? 'd.next_invoice_day';
        $rows = $q->orderByRaw("case when {$by} is null then 1 else 0 end")->orderBy($by, in_array($list, ['started', 'ended'], true) ? 'desc' : 'asc')->orderBy('d.connection_id')->orderBy('d.odoo_id')
            ->when($this->names, fn (Builder $w) => $w->leftJoin('odoo_partners as c', fn ($j) => $j->on('c.connection_id', '=', 'd.connection_id')->on('c.odoo_id', '=', 'd.partner_odoo_id'))->addSelect('c.name as customer'))
            ->forPage($page, self::PER_PAGE)->addSelect(['d.name', 'd.recurring_monthly', 'd.currency_code', 'd.starts_day', 'd.ends_day', 'd.next_invoice_day'])->get();
        $day = fn (mixed $v) => $v === null ? null : substr((string) $v, 0, 10);

        return new LengthAwarePaginator($rows->map(fn ($r) => ['name' => $r->name ?: '—', 'customer' => $this->names ? $r->customer : null,
            'monthly' => $r->recurring_monthly === null ? null : Money::of((string) $r->recurring_monthly, (string) $r->currency_code)->toString(), 'currency' => CurrencyCode::label((string) $r->currency_code),
            'starts' => $day($r->starts_day), 'ends' => $day($r->ends_day), 'next_invoice' => $day($r->next_invoice_day)]), $count, self::PER_PAGE, $page);
    }

    public function coverage(): Coverage
    {
        return $this->coverage;
    }

    public function names(): bool
    {
        return $this->names;
    }

    // ── الاستعلامات ──

    private function named(string $list): Builder
    {
        [$from, $to, $soon] = $this->days();
        $state = ['ended' => self::CLOSED, 'paused' => self::PAUSED][$list] ?? self::RUNNING;
        $q = $this->all();
        // ما أُغلق أو جُدّد في الفترة نفسِها بدأ فيها أيضاً
        if ($list === 'started') return $this->within($q->whereIn('d.subscription_state', [self::RUNNING, self::PAUSED, self::RENEWED, self::CLOSED]), 'd.starts_day', $from, $to);
        $q->where('d.subscription_state', $state);

        return match ($list) {
            'ended' => $this->within($q, 'd.ends_day', $from, $to),
            'renewing' => $this->within($q, 'd.ends_day', $to, $soon),
            'overdue' => $q->where('d.next_invoice_day', '<', $to),
            default => $q,
        };
    }

    private function within(Builder $q, string $col, string $from, string $to): Builder
    {
        return $q->where($col, '>=', $from)->where($col, '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString());
    }

    private function orders(): Builder
    {
        return DB::table('odoo_sales_orders as d')->whereIn('d.odoo_company_id', $this->sources->pluck('id')->all())->whereNull('d.removed_at')->whereIn('d.state', ['sale', 'done']);
    }

    private function all(): Builder
    {
        return $this->orders()->where('d.is_subscription', true);
    }

    /** @return array{0: string, 1: string, 2: string} بدايةُ الحركة، وآخرُ يومٍ مكتمل، وآخرُ ما «اقترب» */
    private function days(): array
    {
        $to = (string) $this->coverage->asOf;
        $r = DateRange::of(CarbonImmutable::parse($to, 'UTC')->subDays(29)->toDateString(), $to, 'days');

        return [$r->from(), $to, CarbonImmutable::parse($to, 'UTC')->addDays(self::SOON)->toDateString()];
    }
}
