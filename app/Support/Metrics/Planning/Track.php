<?php

namespace App\Support\Metrics\Planning;

use App\Models\User;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\Kept;
use App\Support\Metrics\Commerce\Units;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MoneySum;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **تاريخُ رقمٍ واحدٍ لشركةٍ واحدة، يوماً بيوم، من مصدره كلَّ مرّة** — منه تُقرأ الموازنةُ ويُبنى التوقع.
 *
 * لا جدولَ لقطاتٍ للمال: ما له تاريخٌ في المصدر يُعاد حسابُه منه، فالتصحيحُ في أودو يصل إلى الشهر الماضي أيضاً. وشهرُه هنا يساوي
 * شهرَه في شاشة المبيعات والدفاتر إلى الفلس.
 *
 * يُسأل بالترتيب: الحقّ، ثم المصدر، ثم الحداثة، ثم العملة.
 */
final class Track
{
    /** ثلاثُ سنواتٍ يُتعلَّم منها، وفوقها الشهرُ الجاري */
    public const MONTHS = 36;

    private const KEEP_MINUTES = 60;

    /** أبعدُ من هذا والمصدرُ متوقّف: لا يُبنى عليه توقع */
    public const STALE_DAYS = 7;

    private ?History $history = null;

    /** @var array<int, array<string, mixed>> */
    private array $forecasts = [];

    /**
     * @param  array<string, BigDecimal|null>  $days
     * @param  list<string>  $notes
     */
    private function __construct(
        public readonly string $basis,
        public readonly string $companyId,
        public readonly string $state,
        public readonly ?string $reason,
        public readonly ?string $currency = null,
        public readonly ?string $asOf = null,
        public readonly ?string $since = null,
        public readonly ?string $through = null,
        public readonly array $notes = [],
        public readonly bool $whole = false,
        private readonly array $days = [],
        private readonly ?SalesFacts $facts = null,
        private readonly ?Coverage $coverage = null,
        private readonly ?Collection $sources = null,
        public readonly ?string $readFrom = null,   // أوّلُ يومٍ قُرئ
    ) {
    }

    public static function for(?User $u, string $companyId, string $basis): self
    {
        if (Basis::isBooks($basis)) return self::ofBooks(Books::for($u, $companyId), $basis);
        $why = MirrorScope::denied($u);
        if ($why !== null || ! hub_can($u, MetricRegistry::get($basis)->permission, 'v')) return new self($basis, $companyId, Unavailable::NOT_PERMITTED, Unavailable::text(Unavailable::NOT_PERMITTED, $why));

        $of = MirrorScope::sources($u, [$companyId]);

        return self::ofSales($of, $companyId, $basis, RemovedSource::codeFor($u, $companyId, $of, Unavailable::NO_SOURCE));
    }

    /** للعمل المجدول. الناتجُ لا يُعرض إلا على من يجتاز بابَ مصدره لهذه الشركة */
    public static function forCompany(string $companyId, string $basis): self
    {
        if (Basis::isBooks($basis)) return self::ofBooks(Books::forCompany($companyId), $basis);
        $of = MirrorScope::forCompany($companyId);

        return self::ofSales($of, $companyId, $basis, RemovedSource::code($companyId, $of, Unavailable::NO_SOURCE));
    }

    /** @param Collection<int, \App\Models\Mirror\OdooCompany> $sources */
    private static function ofSales(Collection $sources, string $companyId, string $basis, string $none): self
    {
        $c = Coverage::of($sources, [$basis === MetricRegistry::INVOICED ? 'invoices' : 'orders'], $none);
        $no = fn (string $state, ?string $reason = null) => new self($basis, $companyId, $state, $reason ?? Unavailable::text($state));
        if (! $c->isOk()) return $no($c->state, $c->reason);
        if ($c->since === null || $c->since > $c->asOf) return $no(Unavailable::BEFORE_COVERAGE, 'لا مستندَ في المصدر حتى ' . $c->asOf);
        if (($currency = SalesMetrics::currencyOf($sources)) === null) return $no(Unavailable::CURRENCY_UNKNOWN);

        $facts = new SalesFacts(MetricRegistry::get($basis), $sources, $currency, $converter = new CurrencyConverter(new HubExchangeRates()));
        $range = DateRange::of(max($c->since, self::from((string) $c->asOf)), (string) $c->asOf, 'days');
        $days = [];
        foreach ((new Kept($sources, $c, $facts))->rows('planning.days.' . $basis, $range, fn () => $facts->days($range)) as $r) {
            $day = substr((string) $r->day, 0, 10);
            $days[$day] ??= new MoneySum($currency, $converter);
            $days[$day]->add(SalesFacts::exact($r->amount), (string) $r->currency, $day);
        }

        return new self($basis, $companyId, 'ok', null, $currency, $c->asOf, $c->since, $c->through?->toIso8601String(), $c->notes, $c->isWhole() && $c->held === 0,
            array_map(fn (MoneySum $s) => $s->isComplete() ? $s->total()->amount : null, $days), $facts, $c, $sources, $range->from());
    }

    /** من دفترٍ فُتح بحقِّ قارئه */
    public static function ofOpenBooks(Books $b, string $basis): self
    {
        return self::ofBooks($b, $basis);
    }

    private static function ofBooks(Books $b, string $basis): self
    {
        $w = $b->at('books', $yesterday = self::yesterday());
        if ($w->stop !== null) return new self($basis, $b->companyId, $w->stop, Unavailable::text($w->stop, $w->detail));
        $asOf = $w->whole ? $w->day() : CarbonImmutable::parse($w->day(), 'UTC')->subDay()->toDateString();
        $since = (string) $b->since('books');
        if ($since === '' || $since > $asOf) return new self($basis, $b->companyId, Unavailable::BEFORE_COVERAGE, 'لا قيدَ في الدفتر حتى ' . $asOf);
        $notes = $w->held > 0 ? ["صفوفٌ وصلت من المصدر ولم تُحفظ بعد ({$w->held})، فالرقمُ قد ينقصها."] : [];
        if ($asOf < $yesterday) $notes[] = "المستوردُ كاملاً حتى {$asOf}، فالقياسُ حتى ذلك اليوم لا حتى أمس.";

        $days = array_map(fn (array $d) => match ($basis) {
            Basis::INCOME => $d['income'],
            Basis::EXPENSE => $d['expense']->plus($d['depreciation']),
            default => $d['income']->minus($d['cost'])->minus($d['expense'])->minus($d['depreciation']),
        }, self::bookDays($b, $from = max($since, self::from($asOf)), $asOf));

        return new self($basis, $b->companyId, 'ok', null, $b->currency, $asOf, $since, $w->through, $notes, $asOf === $yesterday && $w->held === 0, $days, readFrom: $from);
    }

    /**
     * أقسامُ قائمة الدخل يوماً بيوم، والإهلاكُ وحدَه: مصروفٌ لا يخرج به نقد.
     *
     * @return array<string, array{income: BigDecimal, cost: BigDecimal, expense: BigDecimal, depreciation: BigDecimal}>
     */
    public static function bookDays(Books $b, string $from, string $to): array
    {
        return $b->once("planning|{$from}|{$to}", function () use ($b, $from, $to) {
            $out = [];
            foreach ($b->ledger->sources as $s) {
                $parts = ['income' => $b->ledger->idsOf($s, AccountKinds::in('income')), 'cost' => $b->ledger->idsOf($s, AccountKinds::in('cost_of_sales')),
                    'expense' => $b->ledger->idsOf($s, array_values(array_diff(AccountKinds::in('operating_expenses'), ['expense_depreciation']))), 'depreciation' => $b->ledger->idsOf($s, ['expense_depreciation'])];
                $all = array_merge(...array_values($parts));
                if ($all === []) continue;
                $q = Ledger::posted($s)->whereIn('l.account_odoo_id', $all)->where('l.entry_day', '>=', $from)->where('l.entry_day', '<', Ledger::after($to));
                $one = Ledger::exactly('l.debit - l.credit');
                $sums = implode(', ', array_map(fn (string $k) => 'sum(' . ($parts[$k] === [] ? '0' : 'case when l.account_odoo_id in (' . implode(',', array_map('intval', $parts[$k])) . ") then {$one} else 0 end") . ") as {$k}_", array_keys($parts)));
                $key = 'planning:books:' . sha1(implode('|', [$s->id, $from, $to, (string) $b->at('books', $to)->through, (clone $q)->count(), implode(',', $all)]));
                foreach (Cache::remember($key, now()->addMinutes(self::KEEP_MINUTES), fn () => $q->groupBy('l.entry_day')->orderBy('l.entry_day')->selectRaw("l.entry_day as day, {$sums}")->get()->map(fn ($r) => (array) $r)->all()) as $r) {
                    $day = substr((string) $r['day'], 0, 10);
                    foreach (array_keys($parts) as $k) {
                        $v = Ledger::decimal($r[$k . '_']);
                        $out[$day][$k] = ($out[$day][$k] ?? BigDecimal::zero())->plus($k === 'income' ? $v->negated() : $v);
                    }
                }
            }
            ksort($out);

            return $out;
        });
    }

    public static function yesterday(): string
    {
        return CarbonImmutable::now((string) config('app.timezone'))->subDay()->toDateString();
    }

    private static function from(string $asOf): string
    {
        return CarbonImmutable::parse($asOf, 'UTC')->startOfMonth()->subMonthsNoOverflow(self::MONTHS)->toDateString();
    }

    public function isOk(): bool
    {
        return $this->state === 'ok';
    }

    /** أمضى على آخر يومٍ معلومٍ ما يجعل المتوقَّعَ عمّا مضى لا عمّا يأتي؟ */
    public function isStale(): bool
    {
        return $this->asOf === null || $this->asOf < CarbonImmutable::parse(self::yesterday(), 'UTC')->subDays(self::STALE_DAYS)->toDateString();
    }

    public function history(): History
    {
        return $this->history ??= History::of($this->days, (string) $this->readFrom, (string) $this->asOf);
    }

    /**
     * ما حصل في شهرٍ بدأ، حتى آخر يومٍ معلوم. null = لا يُعرف: قبل أوّل يومٍ مستورد، أو ينقصه سعرُ صرف، أو أقدمُ ممّا يُقرأ هنا.
     */
    public function actual(string $month): ?BigDecimal
    {
        if (! $this->isOk() || $month . '-01' > $this->asOf || $month . '-01' < $this->readFrom) return null;
        $sum = BigDecimal::zero();
        foreach ($this->days as $day => $v) {
            if (! str_starts_with($day, $month)) continue;
            if ($v === null) return null;
            $sum = $sum->plus($v);
        }

        return $sum;
    }

    /** أكتمل هذا الشهرُ فيما نعرف؟ */
    public function isOver(string $month): bool
    {
        return $this->isOk() && $month . '-' . History::daysIn($month) <= (string) $this->asOf;
    }

    /** @param int $steps شهورٌ أوّلُها الجاري @return array<string, mixed> بشكل `Forecast::of` */
    public function forecast(int $steps): array
    {
        $no = fn (string $state, ?string $reason) => ['state' => $state, 'reason' => $reason, 'method' => null, 'months' => [], 'error' => null, 'turn' => null, 'lean' => null, 'trials' => []];
        if (! $this->isOk()) return $no($this->state, $this->reason);
        if ($this->isStale()) return $no(Unavailable::SOURCE_BEHIND, "المستوردُ واقفٌ عند {$this->asOf}، فلا يُتوقَّع منه ما بعد اليوم");
        if (! $this->history()->known) return $no(Unavailable::MISSING_EXCHANGE_RATE, Unavailable::text(Unavailable::MISSING_EXCHANGE_RATE));

        return $this->forecasts[$steps] ??= Forecast::of($this->history(), $steps, $this->basis === Basis::SALES, $this->basis === Basis::PROFIT);
    }

    /**
     * القطعُ المبيعة في شهورٍ متتابعة، كلٌّ بوحدة صنفه. والخدماتُ لا تُعدّ قطعاً: إيرادُها وإيرادُ ما لا صنفَ له في `other`.
     *
     * @return array{quantity: ?BigDecimal, other: ?BigDecimal, reason: ?string}
     */
    public function units(string $from, string $to): array
    {
        $no = fn (string $reason) => ['quantity' => null, 'other' => null, 'reason' => $reason];
        if ($this->basis !== Basis::SALES || ! $this->isOk() || $this->facts === null || $this->coverage === null || $this->sources === null) return $no('لا كميّةَ لهذا الرقم');
        $range = DateRange::of($from . '-01', min($to . '-' . History::daysIn($to), (string) $this->asOf), 'days');
        $facts = $this->facts;
        $kept = new Kept($this->sources, $this->coverage, $facts);
        $rows = $kept->rows('planning.units', $range, fn () => $facts->joinLines($facts->documents($range))->whereNotNull('l.product_odoo_id')
            ->groupBy('d.connection_id', 'l.product_odoo_id', 'l.uom_odoo_id')->orderBy('d.connection_id')->orderBy('l.product_odoo_id')->orderBy('l.uom_odoo_id')
            ->selectRaw('d.connection_id as c, l.product_odoo_id as p, l.uom_odoo_id as u, sum(' . SalesFacts::summable('l.quantity') . ') as q, sum(case when l.quantity is null then 1 else 0 end) as untold')->get());
        $connections = $this->sources->pluck('connection_id')->unique()->values()->all();
        $items = DB::table('odoo_products')->whereIn('connection_id', $connections)->get(['connection_id', 'odoo_id', 'stockable', 'uom_odoo_id'])->keyBy(fn ($r) => "{$r->connection_id}:{$r->odoo_id}");
        $service = fn (string $item) => ($items[$item] ?? null)?->stockable !== null && ! $items[$item]->stockable;
        $uoms = new Units($connections);
        $sum = $other = BigDecimal::zero();
        foreach ($rows as $r) {
            if ($service("{$r->c}:{$r->p}")) continue;
            $item = $items["{$r->c}:{$r->p}"] ?? null;
            $q = (int) $r->untold > 0 ? null : $uoms->convert((string) $r->c, SalesFacts::exact($r->q), $r->u === null ? null : (int) $r->u, $item?->uom_odoo_id === null ? null : (int) $item->uom_odoo_id);
            if ($q === null) return $no('بنودُ بيعٍ بلا كميّةٍ أو بوحدةٍ لا تُحوَّل إلى وحدة صنفها، فلا يُفصل السعرُ عن الكميّة');
            $sum = $sum->plus($q);
        }
        foreach ($facts->groups($range, 'product', null, fn (\Closure $read) => $kept->rows('planning.items', $range, $read)) as $key => $money) {
            if ($key !== SalesFacts::NONE && ! $service(substr($key, 2))) continue;
            if (! $money->isComplete()) return $no(Unavailable::text(Unavailable::MISSING_EXCHANGE_RATE));
            $other = $other->plus($money->total()->amount);
        }

        return ['quantity' => $sum, 'other' => $other, 'reason' => null];
    }
}
