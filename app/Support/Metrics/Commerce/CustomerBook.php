<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Delta;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **من عملاؤنا، ومن توقّف منهم** — من أوامر البيع المؤكّدة وحدها، وبمبالغ `sales.confirmed` نفسِها، فمجموعُ الشرائح
 * هو رقمُ المبيعات في المدّة ذاتها.
 *
 * العميلُ هو **العميلُ التجاريّ**: فروعُه وجهاتُ اتصاله واحد (`SalesFacts::CUSTOMER`)، داخل حساب أودو الواحد.
 * ولا يُعدّ عميلٌ قبل أن يكتمل استيرادُ الأطراف: الفرعُ قبلها عميلٌ مستقلّ في العين.
 * والعددُ والمجموعُ لمن يقرأ المبيعات، والأسماءُ لمن يجتاز `MirrorScope::seesCustomers` وحدَه.
 *
 * **المتوقّف** بإيقاعه هو لا بعددِ أيّامٍ واحدٍ للجميع: اشترى في `RHYTHM_MIN` أيّامٍ متفرّقةٍ على الأقلّ، ثم مضى على
 * آخر أمرٍ ثلاثةُ أضعاف فجوته المعتادة، وأسبوعان، وأكثرُ من أطول انقطاعٍ سابقٍ له. وصاحبُ اشتراكٍ جارٍ في أودو يُفوتر
 * بلا أمرٍ جديد، فلا يُعدّ متوقّفاً ولا خاملاً ولا مفقوداً. ولا يقول أكثرَ من ذلك: أمرٌ
 * مسوَّدٌ أو شراءٌ عبر شركةٍ أخرى يبدو هنا صمتاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Segmentation/RfmSegmentation.php
 *        وAnalytics/Kpi/CustomerDirectory.php (`gaps`) وIntelligence/Insights/Detectors/CustomerInactivity.php
 */
final class CustomerBook
{
    public const YEAR = 365;
    public const RHYTHM_DAYS = 730;
    public const RHYTHM_MIN = 4;
    public const GAPS = 3;
    public const FLOOR_DAYS = 14;

    /** شرائحُ من ابتعد: صاحبُ الاشتراك الجاري لا يُسمّى بأيٍّ منها */
    private const AWAY = ['cannot_lose', 'at_risk', 'lost', 'hibernating'];
    public const SUBSCRIBED = 'subscribed';
    public const SUBSCRIBED_SAYS = ['label' => 'مشتركون', 'says' => 'آخرُ أمرٍ لهم قديم، ولهم اشتراكٌ جارٍ في أودو يُفوتر بلا أمرٍ جديد', 'condition' => 'اشتراكٌ حالُه «جارٍ»، وآخرُ أمرٍ خارجَ حدود القريب'];

    public readonly Coverage $coverage;

    public readonly ?string $currency;

    private readonly CurrencyConverter $converter;

    private readonly ?SalesFacts $facts;

    private readonly ?Kept $kept;

    /** @param Collection<int, OdooCompany> $sources */
    private function __construct(private readonly Collection $sources, public readonly bool $names, string $none)
    {
        $this->coverage = Coverage::of($sources, ['orders'], $none, ['customers']);
        $this->currency = $sources->isEmpty() ? null : SalesMetrics::currencyOf($sources);
        $this->converter = new CurrencyConverter(new HubExchangeRates());
        $this->facts = $this->currency === null ? null : new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), $sources, $this->currency, $this->converter);
        $this->kept = $this->facts === null ? null : new Kept($sources, $this->coverage, $this->facts);
    }

    public static function forReader(?User $u, string $companyId): self
    {
        return PerRequest::once("customers:{$u?->id}:{$companyId}", fn () => new self($s = MirrorScope::sources($u, [$companyId]), MirrorScope::seesCustomers($u),
            MirrorScope::denied($u) === null ? RemovedSource::codeFor($u, $companyId, $s, Unavailable::NO_SOURCE) : Unavailable::NOT_PERMITTED));
    }

    /** للعمل المجدول: الناتجُ لا يُعرض إلا على من يجتاز `seesCustomers` لهذه الشركة */
    public static function forCompany(string $companyId): self
    {
        return new self($s = MirrorScope::forCompany($companyId), true, RemovedSource::code($companyId, $s, Unavailable::NO_SOURCE));
    }

    /** @return Collection<int, OdooCompany> */
    public function sources(): Collection
    {
        return $this->sources;
    }

    // ── الشرائح ──

    /**
     * @return array{state: string, reason: ?string, window: ?array<string, mixed>, currency: ?string, customers: int, total: ?string,
     *     segments: list<array<string, mixed>>, unnamed: ?array{amount: string}, cuts: ?array<string, list<string>>, cuts_currency: ?string,
     *     members: array<string, array<string, mixed>>}
     */
    public function segments(): array
    {
        return $this->memo['segments'] ??= $this->measureSegments();
    }

    /** @var array<string, mixed> */
    private array $memo = [];

    private function measureSegments(): array
    {
        $base = CurrencyCode::iso(Currency::base());
        $empty = ['state' => 'ok', 'reason' => null, 'window' => null, 'currency' => $this->currency, 'customers' => 0, 'total' => null, 'segments' => [],
            'unnamed' => null, 'cuts' => null, 'cuts_currency' => $base, 'members' => []];
        $no = fn (string $code, ?string $more = null) => ['state' => $code, 'reason' => Unavailable::text($code, $more)] + $empty;
        if (! $this->coverage->isOk()) return ['state' => $this->coverage->state, 'reason' => $this->coverage->reason] + $empty;
        if ($this->facts === null || $base === null) return $no(Unavailable::CURRENCY_UNKNOWN);
        if (($range = $this->coverage->window(self::YEAR)) === null) return ['total' => Money::zero($this->currency)->toString()] + $empty;

        $cuts = CommerceSettings::rfm();
        try {
            $limits = array_map(fn (string $c) => $this->converter->convert(Money::of($c, $base), (string) $this->currency, $range->to())->amount, $cuts['amounts']);
        } catch (MissingExchangeRateException $e) {
            return $no(Unavailable::MISSING_EXCHANGE_RATE, "حدودُ القيمة مكتوبةٌ بـ{$base}، ولا سعرَ لها إلى {$this->currency}");
        }
        $amounts = $this->amounts($range);
        if (is_string($amounts)) return $no(Unavailable::MISSING_EXCHANGE_RATE, $amounts);

        $members = [];
        // الجمعُ بالمبالغ التامّة والتقريبُ مرّةً عند الكتابة: فالمجموعُ هو رقمُ المبيعات
        $total = $zero = Money::zero($this->currency);
        $sums = array_fill_keys([...array_keys(RfmRules::SEGMENTS), self::SUBSCRIBED], [0, $zero]);
        $subscribed = $this->subscribed();
        foreach ($this->activity($range) as $key => $a) {
            $m = $amounts[$key] ?? $zero;
            $days = self::between($a['last'], $range->to());
            $score = [RfmRules::recency($days, $cuts['days']), RfmRules::ascending($a['orders'], $cuts['orders']), RfmRules::ascending($m->amount, $limits)];
            $in = RfmRules::match(...$score);
            if (isset($subscribed[$key]) && in_array($in, self::AWAY, true)) $in = self::SUBSCRIBED;
            $sums[$in] = [$sums[$in][0] + 1, $sums[$in][1]->plus($m)];
            $total = $total->plus($m);
            $members[$key] = ['segment' => $in, 'orders' => $a['orders'], 'last' => $a['last'], 'days' => $days, 'amount' => $m->toString(), 'scores' => implode('', $score)];
        }
        uksort($members, fn ($x, $y) => BigDecimal::of($members[$y]['amount'])->compareTo($members[$x]['amount']) ?: strcmp((string) $x, (string) $y));
        $none = $amounts[SalesFacts::NONE] ?? null;
        $total = $none === null ? $total : $total->plus($none);

        $segments = [];
        foreach ($sums as $id => [$n, $m]) {
            $segments[] = ($id === self::SUBSCRIBED ? ['key' => $id] + self::SUBSCRIBED_SAYS : ['key' => $id, 'label' => RfmRules::SEGMENTS[$id]['label'], 'says' => RfmRules::SEGMENTS[$id]['says'],
                'condition' => RfmRules::condition($id, array_map(fn ($c) => array_map(fn ($v) => Money::group($v), $c), $cuts), CurrencyCode::label($base))]) + [
                'customers' => $n, 'amount' => $m->toString(), 'share' => Delta::percentOf($m->amount, $total->amount, 1)];
        }

        return ['window' => $range->toArray(), 'customers' => count($members), 'total' => $total->toString(), 'segments' => $segments,
            'unnamed' => $none === null ? null : ['amount' => $none->toString()], 'cuts' => $cuts, 'members' => $members] + $empty;
    }

    // ── من توقّف ──

    /**
     * @return array{state: string, reason: ?string, window: ?array<string, mixed>, currency: ?string, regular: int, irregular: int, subscribed: int,
     *     rows: array<string, array{orders: int, visits: int, first: string, last: string, silent: int, every: string, longest: int, missed: string, amount: string, important: bool}>}
     *     الصفوفُ بمفتاح العميل، والأكبرُ قيمةً أوّلاً. و`irregular` من لا إيقاعَ له بعد: لا يُحكم عليه.
     *     و`subscribed` من طال صمتُه وله اشتراكٌ جارٍ: خارجَ القائمة
     */
    public function lapsed(): array
    {
        return $this->memo['lapsed'] ??= $this->measureLapsed();
    }

    private function measureLapsed(): array
    {
        $empty = ['state' => 'ok', 'reason' => null, 'window' => null, 'currency' => $this->currency, 'regular' => 0, 'irregular' => 0, 'subscribed' => 0, 'rows' => []];
        $no = fn (string $code, ?string $more = null) => ['state' => $code, 'reason' => Unavailable::text($code, $more)] + $empty;
        if (! $this->coverage->isOk()) return ['state' => $this->coverage->state, 'reason' => $this->coverage->reason] + $empty;
        if ($this->facts === null) return $no(Unavailable::CURRENCY_UNKNOWN);
        if (($range = $this->coverage->window(self::RHYTHM_DAYS)) === null) return $empty;

        $regular = $irregular = 0;
        $quiet = [];
        foreach ($this->activity($range) as $key => $a) {
            if ($a['visits'] < self::RHYTHM_MIN) {
                $irregular++;
                continue;
            }
            $regular++;
            $silent = self::between($a['last'], $range->to());
            // ضربٌ لا قسمة: الصمتُ ≥ ثلاثةِ أضعاف (المدى ÷ عدد الفجوات)
            if ($silent >= self::FLOOR_DAYS && $silent * ($a['visits'] - 1) >= self::GAPS * self::between($a['first'], $a['last'])) $quiet[$key] = $a + ['silent' => $silent];
        }
        $empty = ['window' => $range->toArray(), 'regular' => $regular, 'irregular' => $irregular] + $empty;
        $longest = $this->longestGaps($range, array_keys($quiet));
        $quiet = array_filter($quiet, fn (array $a, string $k) => $a['silent'] > $longest[$k], ARRAY_FILTER_USE_BOTH);
        $here = array_diff_key($quiet, $this->subscribed());
        $empty['subscribed'] = count($quiet) - count($here);
        if (($quiet = $here) === []) return $empty;

        $amounts = $this->amounts($range);
        if (is_string($amounts)) return $no(Unavailable::MISSING_EXCHANGE_RATE, $amounts);
        unset($amounts[SalesFacts::NONE]);
        $abc = AbcRanking::of($amounts, (string) $this->currency, CommerceSettings::abc())->entries;
        $rows = [];
        foreach ($quiet as $key => $a) {
            $gap = BigDecimal::of(self::between($a['first'], $a['last']))->dividedBy($a['visits'] - 1, 4, RoundingMode::HalfUp);
            $rows[$key] = $a + ['every' => (string) $gap->toScale(0, RoundingMode::HalfUp), 'longest' => $longest[$key],
                'missed' => (string) BigDecimal::of($a['silent'])->dividedBy($gap, 1, RoundingMode::HalfUp),
                'amount' => $abc[$key]['amount'] ?? Money::zero((string) $this->currency)->toString(), 'important' => ($abc[$key]['class'] ?? '-') === 'A'];
        }
        uksort($rows, fn ($x, $y) => BigDecimal::of($rows[$y]['amount'])->compareTo($rows[$x]['amount']) ?: strcmp((string) $x, (string) $y));

        return ['rows' => $rows] + $empty;
    }

    /** أسماءُ مفاتيحَ خرجت من هذا الكتاب نفسِه. ومن لا يراها يأخذ رقماً لا اسماً @param list<string> $keys @return array<string, string> */
    public function labels(array $keys): array
    {
        if ($keys === [] || $this->facts === null) return [];

        return $this->names ? $this->facts->labels('customer', $keys) : array_fill_keys($keys, 'عميل');
    }

    // ── القراءة ──

    /** من لهم اشتراكٌ جارٍ في أودو @return array<string, true> */
    private function subscribed(): array
    {
        return $this->memo['subscribed'] ??= $this->facts?->joinCustomer(DB::table('odoo_sales_orders as d')->whereIn('d.odoo_company_id', $this->sources->pluck('id')->all())->whereNull('d.removed_at')
            ->whereIn('d.state', ['sale', 'done'])->where('d.is_subscription', true)->where('d.subscription_state', Subscriptions::RUNNING)->whereNotNull('d.partner_odoo_id'))
            ->selectRaw('distinct d.connection_id as c, ' . SalesFacts::CUSTOMER . ' as i')->get()->mapWithKeys(fn ($r) => ["c:{$r->c}:{$r->i}" => true])->all() ?? [];
    }

    /** @return array<string, array{orders: int, visits: int, first: string, last: string}> `visits` أيّامُ شراءٍ متفرّقة: ثلاثةُ أوامرَ في يومٍ زيارةٌ واحدة */
    private function activity(DateRange $range): array
    {
        $out = [];
        foreach ($this->kept->rows('activity', $range, fn () => $this->visits($range)) as $r) {
            $out["c:{$r->g_connection}:{$r->g_id}"] = ['orders' => (int) $r->n, 'visits' => (int) $r->v, 'first' => substr((string) $r->a, 0, 10), 'last' => substr((string) $r->z, 0, 10)];
        }

        return $out;
    }

    /**
     * يُعدّ لكلِّ طرفٍ من الفهرس، ثم يُضمّ الفرعُ إلى أصله. ومن له أكثرُ من طرفٍ تُقرأ أيّامُه: يومٌ اشترى فيه فرعان زيارةٌ واحدة.
     *
     * @return Collection<int, \stdClass>
     */
    private function visits(DateRange $range): Collection
    {
        $by = [];
        foreach ($this->sources as $s) {
            $branches = $this->facts->branches((string) $s->connection_id);
            foreach ($this->facts->documents($range)->where('d.odoo_company_id', $s->id)->whereNotNull('d.partner_odoo_id')->groupBy('d.partner_odoo_id')->orderBy('d.partner_odoo_id')
                ->selectRaw('d.partner_odoo_id as p, count(*) as n, count(distinct d.order_day) as v, min(d.order_day) as a, max(d.order_day) as z')->get() as $r) {
                $by[(string) $s->connection_id][$branches[(int) $r->p] ?? (int) $r->p][] = [(string) $s->id, $r];
            }
        }
        ksort($by);
        $many = $days = [];
        foreach ($by as $c => $of) foreach ($of as $id => $rows) if (count($rows) > 1) foreach ($rows as [$source, $r]) $many[$source][(int) $r->p] = "{$c}:{$id}";
        foreach ($many as $source => $of) {
            foreach (array_chunk(array_keys($of), 10000) as $some) {
                foreach ($this->facts->documents($range)->where('d.odoo_company_id', $source)->whereIn('d.partner_odoo_id', $some)->groupBy('d.partner_odoo_id', 'd.order_day')->orderBy('d.partner_odoo_id')->orderBy('d.order_day')
                    ->selectRaw('d.partner_odoo_id as p, d.order_day as day')->get() as $r) $days[$of[(int) $r->p]][substr((string) $r->day, 0, 10)] = true;
            }
        }
        $out = collect();
        foreach ($by as $c => $of) {
            ksort($of);
            foreach ($of as $id => $rows) {
                $r = array_column($rows, 1);
                $out->push((object) ['g_connection' => $c, 'g_id' => $id, 'n' => array_sum(array_map(fn ($x) => (int) $x->n, $r)), 'v' => count($r) > 1 ? count($days["{$c}:{$id}"] ?? []) : (int) $r[0]->v,
                    'a' => min(array_map(fn ($x) => (string) $x->a, $r)), 'z' => max(array_map(fn ($x) => (string) $x->z, $r))]);
            }
        }

        return $out;
    }

    /** أطولُ انقطاعٍ سابقٍ لكلِّ مرشَّح @param list<string> $keys @return array<string, int> */
    private function longestGaps(DateRange $range, array $keys): array
    {
        $out = array_fill_keys($keys, 0);
        $prev = [];
        foreach (array_chunk($keys, 2000) as $some) {
            $ids = array_map(fn (string $k) => (int) substr((string) strrchr($k, ':'), 1), $some);
            $rows = $this->kept->rows('gaps:' . implode(',', $ids), $range, fn () => $this->bought($range, $ids));
            foreach ($rows as $r) {
                $key = "c:{$r->g_connection}:{$r->g_id}";
                if (! isset($out[$key])) continue;   // المعرّفُ نفسُه في حسابٍ آخر ليس مرشَّحاً
                $day = substr((string) $r->g_day, 0, 10);
                if (isset($prev[$key])) $out[$key] = max($out[$key], self::between($prev[$key], $day));
                $prev[$key] = $day;
            }
        }

        return $out;
    }

    /** أيّامُ الشراء لهؤلاء وفروعهم، متفرّقةً ومرتّبة @param list<int> $ids @return Collection<int, \stdClass> */
    private function bought(DateRange $range, array $ids): Collection
    {
        $ask = array_fill_keys($ids, true);
        $days = [];
        foreach ($this->sources as $s) {
            $branches = $this->facts->branches((string) $s->connection_id);
            $partners = array_values(array_unique([...$ids, ...array_keys(array_filter($branches, fn (int $of) => isset($ask[$of])))]));
            foreach (array_chunk($partners, 10000) as $some) {
                foreach ($this->facts->documents($range)->where('d.odoo_company_id', $s->id)->whereIn('d.partner_odoo_id', $some)->groupBy('d.partner_odoo_id', 'd.order_day')->orderBy('d.partner_odoo_id')->orderBy('d.order_day')
                    ->selectRaw('d.partner_odoo_id as p, d.order_day as day')->get() as $r) {
                    $id = $branches[(int) $r->p] ?? (int) $r->p;
                    if (isset($ask[$id])) $days[(string) $s->connection_id][$id][substr((string) $r->day, 0, 10)] = true;
                }
            }
        }
        $out = collect();
        foreach ($days as $c => $of) foreach ($of as $id => $on) {
            ksort($on);
            foreach (array_keys($on) as $day) $out->push((object) ['g_connection' => $c, 'g_id' => $id, 'g_day' => $day]);
        }

        return $out;
    }

    /** @return array<string, Money>|string نصٌّ = ما ينقص من أسعار الصرف */
    private function amounts(DateRange $range): array|string
    {
        $out = [];
        foreach ($this->facts->groups($range, 'customer', null, fn (\Closure $read) => $this->kept->rows('customer', $range, $read)) as $key => $sum) {
            /** @var MoneySum $sum */
            if (! $sum->isComplete()) return (string) $sum->missingInWords();
            $out[$key] = $sum->total();
        }

        return $out;
    }

    private static function between(string $a, string $b): int
    {
        return intdiv((int) strtotime($b . ' UTC') - (int) strtotime($a . ' UTC'), 86400);   // يومان مجرّدان بلا توقيتٍ صيفيّ
    }
}
