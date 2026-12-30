<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **ماذا سينفد ومتى؟** — كميّاتٌ لا قيمَ لها: المصدرُ لا يعطي تكلفةَ المخزون فلا تُقدَّر.
 *
 * - **المتاح**: مجموعُ المواقع الداخلية ناقصُ المحجوز. وما لم يقل المصدرُ محجوزَه يُقال إنه قبل الحجز.
 * - **البيعُ اليوميّ**: كميّةُ الأوامر المؤكّدة في آخر ٩٠ يوماً مكتملاً ÷ أيّامها. ومن أوّلُ بيعه في المدّة قريبٌ يُقسم على
 *   أيّامه هو، ودون `RATE_MIN_DAYS` لا معدّلَ له.
 * - **ما طُلب ولم يصل**: أوامرُ الشراء المؤكّدة وحدَها. وما فات موعدُه بأكثرَ من `DEAD_DAYS` يُعرض ولا يُعوَّل عليه.
 * - **مهلةُ التوريد**: من يوم الطلب إلى **الموعد المخطَّط**، لأوامرَ وصلت كاملة: ثلاثةٌ للصنف، وإلا ثلاثةٌ لمورّده الأخير،
 *   وإلا إعدادُ المنشأة، وإلا مجهولة. يومُ الوصول الفعليّ لا تحمله المرآة، ولذلك تُسمّى مخطَّطة.
 * - **الاقتراح**: معدّلُ البيع × (المهلة + الاحتياط + مدّة الطلب) − (المتاح + القادم)، متى نزل المتاحُ والقادمُ عمّا يكفي
 *   المهلةَ والاحتياط. وبلا معدّلٍ أو مهلةٍ أو رصيدٍ معلومٍ لا رقمَ يُقترح. ولا أمرَ شراءٍ يُنشأ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Reorder/{ReorderCalculator,LeadTimeReader,PositionReader}.php
 *        (بلا مستوى الخدمة الإحصائيّ: الاحتياطُ هنا أيّامٌ معلنة)
 */
final class StockBook
{
    public const RATE_DAYS = 90;
    public const RATE_MIN_DAYS = 14;
    /** يُنظر إلى ما قبل مدّة المعدّل بمثلها: أكان الصنفُ يُباع قبلها أم هو جديد؟ */
    private const LOOK_DAYS = 180;
    public const LEAD_MIN = 3;
    private const LEAD_LOOK_DAYS = 730;
    public const DEAD_DAYS = 60;

    /** الأعجلُ أوّلاً */
    public const STATES = ['out' => 'نفد', 'short' => 'ينفد قبل وصول التوريد', 'reorder' => 'حان طلبُه', 'ok' => 'يكفي', 'idle' => 'لا بيعَ حديثاً', 'unknown' => 'غيرُ معلوم'];

    public readonly Coverage $stock;

    public readonly Coverage $sales;

    public readonly Coverage $purchases;

    /** @var array{lead: ?int, safety: int, order: int} */
    public readonly array $policy;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $rows = null;

    /** @param Collection<int, OdooCompany> $sources @param Collection<int, OdooCompany> $buying */
    private function __construct(private readonly Collection $sources, private readonly Collection $buying, string $none = Unavailable::NO_SUPPLY, string $noBuying = Unavailable::NO_SUPPLY)
    {
        $this->stock = Coverage::of($sources, ['stock'], $none);
        $this->sales = Coverage::of($sources, ['orders'], $none);
        $this->purchases = Coverage::of($buying, ['purchases'], $noBuying);
        $this->policy = ['lead' => CommerceSettings::leadDays(), 'safety' => CommerceSettings::safetyDays(), 'order' => CommerceSettings::orderDays()];
    }

    public static function forReader(?User $u, string $companyId): self
    {
        $why = fn (string $area) => MirrorScope::deniedArea($area, $u) === null ? Unavailable::NO_SUPPLY : Unavailable::NOT_PERMITTED;

        return new self(MirrorScope::areaSources('stock', $u, [$companyId]), MirrorScope::areaSources('purchases', $u, [$companyId]), $why('stock'), $why('purchases'));
    }

    /** للعمل المجدول: الناتجُ لا يُعرض إلا على من يقرأ المجالَ لهذه الشركة */
    public static function forCompany(string $companyId): self
    {
        return new self(MirrorScope::areaForCompany('stock', $companyId), MirrorScope::areaForCompany('purchases', $companyId));
    }

    /** أيُحكم به اليوم؟ مصدرٌ متوقّفٌ لا يُنبّه ولا يُشفي */
    public function isWhole(): bool
    {
        return $this->stock->isWhole() && $this->sales->isWhole() && $this->purchases->isWhole();
    }

    /**
     * كلُّ صنفٍ له رفّ، الأعجلُ أوّلاً.
     *
     * @return array<string, array{state: string, why: ?string, on_hand: ?string, reserved: ?string, free: ?string, rate: ?string, rate_days: ?int, sold: ?string, cover: ?int, runs_out: ?string,
     *     incoming: ?string, dead: ?string, arrives: ?string, late: bool, lead: ?int, lead_from: ?string, lead_orders: int, suggest: ?string, suggest_why: ?string}>
     */
    public function rows(): array
    {
        if ($this->rows !== null) return $this->rows;
        if (! $this->stock->isOk()) return $this->rows = [];
        [$sold, $levels, $coming, $leads] = [$this->sold(), $this->levels(), $this->coming(), $this->leads()];
        $kinds = $this->kinds();
        $out = [];
        foreach (array_keys($levels + $sold + $coming) as $key) {
            $shelf = $kinds[$key] ?? null;
            // خدمةٌ أو مصروفٌ لا رفَّ له، أو صنفٌ لم يقل المصدرُ أهو مخزون ولا صفَّ رصيدٍ له: لا يُسأل متى ينفد
            if ($shelf === false || ($shelf === null && ! isset($levels[$key]))) continue;
            $out[$key] = $this->judge($levels[$key] ?? ['on_hand' => BigDecimal::zero(), 'reserved' => BigDecimal::zero()], $sold[$key] ?? null, $coming[$key] ?? null, $leads($key));
        }
        $rank = array_flip(array_keys(self::STATES));
        uksort($out, fn ($a, $b) => [$rank[$out[$a]['state']], $out[$a]['cover'] ?? PHP_INT_MAX] <=> [$rank[$out[$b]['state']], $out[$b]['cover'] ?? PHP_INT_MAX]
            ?: BigDecimal::of($out[$b]['sold'] ?? '0')->compareTo($out[$a]['sold'] ?? '0') ?: strcmp((string) $a, (string) $b));

        return $this->rows = $out;
    }

    /** أصنافٌ بيعت ولا يُعرف أهي مخزون: لا تظهر في الجدول ويُقال عددُها */
    public function unclassified(): int
    {
        if (! $this->stock->isOk()) return 0;
        [$levels, $kinds] = [$this->levels(), $this->kinds()];

        return count(array_filter(array_keys($this->sold()), fn (string $k) => ! isset($levels[$k]) && ($kinds[$k] ?? null) === null));
    }

    private function judge(array $level, ?array $sold, ?array $coming, array $lead): array
    {
        $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
        $free = $level['on_hand']->minus($level['reserved'] ?? 0);
        $rate = $sold['rate'] ?? null;
        $cover = null;
        if ($rate !== null) $cover = $free->isPositive() ? $free->dividedBy($rate, 0, RoundingMode::Down)->toInt() : 0;
        $known = $this->purchases->isOk();
        $incoming = $known ? ($coming['quantity'] ?? BigDecimal::zero()) : null;
        $gap = $known && ($coming['unknown'] ?? false);   // بندٌ لم يقل المصدرُ ما وصل منه
        $next = $coming['next'] ?? null;
        $late = $next === null && $incoming !== null && $incoming->isPositive();
        $supply = $next ?? ($lead['days'] === null ? null : CarbonImmutable::parse($today, 'UTC')->addDays($lead['days'])->toDateString());
        $runsOut = $cover === null ? null : CarbonImmutable::parse($today, 'UTC')->addDays($cover)->toDateString();

        [$suggest, $why, $due] = $this->suggest($free, $rate, $incoming, $gap, $lead['days'], $sold);
        $state = match (true) {
            $rate === null => $sold === null || ! $sold['positive'] ? ($this->sales->isOk() ? 'idle' : 'unknown') : 'unknown',
            ! $free->isPositive() => 'out',
            $supply === null => 'unknown',
            ! $known => $cover > $lead['days'] + $this->policy['safety'] ? 'ok' : 'unknown',   // قد يكون في الطريق ما لا نراه
            $runsOut < $supply => 'short',
            $due => 'reorder',
            default => 'ok',
        };

        return ['state' => $state, 'why' => $state === 'unknown' ? ($rate === null ? ($sold['why'] ?? $this->sales->reason) : ($lead['days'] === null ? 'مهلةُ التوريد غيرُ معلومة' : 'ما طُلب من المورّد غيرُ معلوم')) : null,
            'on_hand' => self::plain($level['on_hand']), 'reserved' => self::plain($level['reserved']), 'free' => self::plain($free),
            'rate' => $rate === null ? null : self::plain($rate->toScale(2, RoundingMode::HalfUp)), 'rate_days' => $sold['days'] ?? null, 'sold' => self::plain($sold['quantity'] ?? null),
            'cover' => $cover, 'runs_out' => $runsOut, 'incoming' => self::plain($incoming), 'dead' => isset($coming['dead']) && $coming['dead']->isPositive() ? self::plain($coming['dead']) : null,
            'arrives' => $next, 'late' => $late, 'lead' => $lead['days'], 'lead_from' => $lead['from'], 'lead_orders' => $lead['orders'], 'suggest' => self::plain($suggest), 'suggest_why' => $why];
    }

    /** @return array{0: ?BigDecimal, 1: ?string, 2: bool} الكميّة، أو لماذا لا كميّة، وأحان الطلب */
    private function suggest(BigDecimal $free, ?BigDecimal $rate, ?BigDecimal $incoming, bool $gap, ?int $lead, ?array $sold): array
    {
        if ($rate === null) return [null, $sold['why'] ?? ($this->sales->isOk() ? 'لا بيعَ في المدّة' : (string) $this->sales->reason), false];
        if ($lead === null) return [null, 'مهلةُ التوريد غيرُ معلومة', false];
        if ($incoming === null) return [null, 'ما طُلب من المورّد غيرُ معلوم: ' . $this->purchases->reason, false];
        if ($gap) return [null, 'أمرُ شراءٍ قائمٌ لم يقل المصدرُ ما وصل منه', false];
        $have = $free->plus($incoming);
        $need = fn (int $days) => $rate->multipliedBy($days);
        if ($have->isGreaterThan($need($lead + $this->policy['safety']))) return [null, $incoming->isPositive() ? 'ما في الطريق يكفي إن وصل' : 'لا حاجةَ بعد', false];

        return [$need($lead + $this->policy['safety'] + $this->policy['order'])->minus($have)->toScale(0, RoundingMode::Up), null, true];
    }

    // ── القراءة ──

    private array $memo = [];

    /** @return array<string, array{on_hand: BigDecimal, reserved: ?BigDecimal}> */
    private function levels(): array
    {
        return $this->memo['levels'] ??= (function () {
            $out = [];
            foreach (DB::table('odoo_stock_levels')->whereIn('odoo_company_id', $this->ids())->whereNull('removed_at')->whereNotNull('product_odoo_id')->groupBy('connection_id', 'product_odoo_id')
                ->selectRaw('connection_id, product_odoo_id, sum(' . SalesFacts::summable('quantity') . ') as q, sum(' . SalesFacts::summable('reserved') . ') as r, count(*) as n, count(reserved) as told')->get() as $r) {
                $out["p:{$r->connection_id}:{$r->product_odoo_id}"] = ['on_hand' => SalesFacts::exact($r->q), 'reserved' => (int) $r->told === (int) $r->n ? SalesFacts::exact($r->r) : null];
            }

            return $out;
        })();
    }

    /** @return array<string, array{quantity: BigDecimal, positive: bool, days: ?int, rate: ?BigDecimal, why: ?string}> */
    private function sold(): array
    {
        return $this->memo['sold'] ??= (function () {
            $range = $this->sales->isOk() ? $this->sales->window(self::LOOK_DAYS) : null;
            if ($range === null) return [];
            $from = max($range->from(), CarbonImmutable::parse($range->to(), 'UTC')->subDays(self::RATE_DAYS - 1)->toDateString());
            $one = SalesFacts::summable('l.quantity');
            $out = [];
            $facts = new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), $this->sources, '', new CurrencyConverter(new HubExchangeRates()));
            // بنودُ الأوامر المؤكّدة بالشروط التي يجمع بها رقمُ المبيعات نفسُه
            foreach ((new Kept($this->sources, $this->sales, $facts))->rows('quantity', $range, fn () => $facts->joinLines($facts->documents($range))->whereNotNull('l.product_odoo_id')->groupBy('d.connection_id', 'l.product_odoo_id')
                ->selectRaw("d.connection_id as c, l.product_odoo_id as p, min(d.order_day) as first_day, sum(case when d.order_day >= ? then {$one} else 0 end) as q, sum(case when d.order_day >= ? and l.quantity is null then 1 else 0 end) as untold", [$from, $from])->get()) as $r) {
                $q = SalesFacts::exact($r->q);
                $first = max($from, substr((string) $r->first_day, 0, 10));
                $days = (int) CarbonImmutable::parse($first, 'UTC')->diffInDays(CarbonImmutable::parse($range->to(), 'UTC')) + 1;
                $why = match (true) {
                    (int) $r->untold > 0 => 'بنودُ بيعٍ بلا كميّةٍ في المصدر',
                    ! $q->isPositive() => 'لا بيعَ في المدّة',
                    $days < self::RATE_MIN_DAYS => 'أوّلُ بيعه منذ أقلَّ من ' . self::RATE_MIN_DAYS . ' يوماً، فلا معدّلَ له بعد',
                    default => null,
                };
                $out["p:{$r->c}:{$r->p}"] = ['quantity' => $q, 'positive' => $q->isPositive() || (int) $r->untold > 0, 'days' => $days, 'why' => $why,
                    'rate' => $why === null ? $q->dividedBy($days, 8, RoundingMode::HalfUp) : null];
            }

            return $out;
        })();
    }

    /** بنودُ الشراء المؤكّد التي لم تصل كاملة (p أمرٌ، l بند) */
    private function open(): Builder
    {
        return $this->bought()->where(fn ($w) => $w->whereNull('l.received')->orWhereColumn('l.received', '<', 'l.quantity'));
    }

    private function bought(): Builder
    {
        return DB::table('odoo_purchase_orders as p')->join('odoo_purchase_order_lines as l', 'l.purchase_id', '=', 'p.id')
            ->whereIn('p.odoo_company_id', $this->buying->pluck('id')->all())->whereNull('p.removed_at')->whereNull('l.removed_at')->whereIn('p.state', ['purchase', 'done'])->whereNotNull('l.product_odoo_id');
    }

    /** @return array<string, array{quantity: BigDecimal, dead: BigDecimal, unknown: bool, next: ?string}> */
    private function coming(): array
    {
        return $this->memo['coming'] ??= (function () {
            if (! $this->purchases->isOk()) return [];
            $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
            $dead = CarbonImmutable::parse($today, 'UTC')->subDays(self::DEAD_DAYS)->toDateString();
            $out = [];
            foreach ($this->open()->groupBy('p.connection_id', 'l.product_odoo_id', 'day')
                ->selectRaw('p.connection_id as c, l.product_odoo_id as i, coalesce(l.planned_day, p.planned_day, p.order_day) as day, sum(' . SalesFacts::summable('l.quantity - coalesce(l.received, 0)') . ') as q, sum(case when l.received is null then 1 else 0 end) as untold')->get() as $r) {
                $day = $r->day === null ? null : substr((string) $r->day, 0, 10);
                $a = $out[$key = "p:{$r->c}:{$r->i}"] ?? ['quantity' => BigDecimal::zero(), 'dead' => BigDecimal::zero(), 'unknown' => false, 'next' => null];
                $in = $day !== null && $day < $dead ? 'dead' : 'quantity';
                $a[$in] = $a[$in]->plus(SalesFacts::exact($r->q));
                if ($in === 'quantity') {
                    $a['unknown'] = $a['unknown'] || (int) $r->untold > 0;
                    if ($day !== null && $day >= $today) $a['next'] = $a['next'] === null ? $day : min($a['next'], $day);
                }
                $out[$key] = $a;
            }

            return $out;
        })();
    }

    /** @return \Closure(string): array{days: ?int, from: ?string, orders: int} */
    private function leads(): \Closure
    {
        $items = $vendors = $last = $span = [];
        if ($this->purchases->isOk()) {
            $since = CarbonImmutable::now((string) config('app.timezone'))->subDays(self::LEAD_LOOK_DAYS)->toDateString();
            // أمرٌ واحدٌ شاهدٌ واحدٌ وإن تعدّدت بنودُه. وموعدٌ في يوم الطلب نفسِه موعدٌ لم يُدخَل
            foreach ($this->bought()->where('p.order_day', '>=', $since)->orderBy('p.order_day')->orderBy('p.odoo_id')->orderBy('l.odoo_id')
                ->get(['p.id', 'p.connection_id as c', 'p.partner_odoo_id as v', 'l.product_odoo_id as i', 'p.order_day as a', DB::raw('coalesce(l.planned_day, p.planned_day) as z'), 'l.quantity as q', 'l.received as got']) as $r) {
                $item = "p:{$r->c}:{$r->i}";
                $vendor = $r->v === null ? null : "{$r->c}:{$r->v}";
                $last[$item] = $vendor;
                if ($r->z === null || $r->got === null || BigDecimal::of((string) $r->got)->isLessThan((string) $r->q)) continue;
                $days = $span[$r->a . $r->z] ??= (int) CarbonImmutable::parse(substr((string) $r->a, 0, 10), 'UTC')->diffInDays(CarbonImmutable::parse(substr((string) $r->z, 0, 10), 'UTC'), false);
                if ($days <= 0) continue;
                $items[$item][$r->id] = max($items[$item][$r->id] ?? 0, $days);
                if ($vendor !== null) $vendors[$vendor][$r->id] = max($vendors[$vendor][$r->id] ?? 0, $days);
            }
        }
        $mean = fn (array $d) => (int) ceil(array_sum($d) / count($d));

        return function (string $key) use ($items, $vendors, $last, $mean): array {
            $own = $items[$key] ?? [];
            if (count($own) >= self::LEAD_MIN) return ['days' => $mean($own), 'from' => 'item', 'orders' => count($own)];
            $of = $vendors[$last[$key] ?? ''] ?? [];
            if (count($of) >= self::LEAD_MIN) return ['days' => $mean($of), 'from' => 'vendor', 'orders' => count($of)];

            return ['days' => $this->policy['lead'], 'from' => $this->policy['lead'] === null ? null : 'setting', 'orders' => 0];
        };
    }

    /** @return array<string, ?bool> الصنفُ ⇒ أله رفّ؟ */
    private function kinds(): array
    {
        return $this->memo['kinds'] ??= DB::table('odoo_products')->whereIn('connection_id', $this->sources->pluck('connection_id')->unique()->values()->all())->whereNotNull('stockable')
            ->get(['connection_id', 'odoo_id', 'stockable'])->mapWithKeys(fn ($r) => ["p:{$r->connection_id}:{$r->odoo_id}" => (bool) $r->stockable])->all();
    }

    /** أسماءُ أصنافٍ خرجت من هذا الكتاب نفسِه @param list<string> $keys @return array<string, string> */
    public function labels(array $keys): array
    {
        $ids = array_map(fn (string $k) => (int) substr((string) strrchr($k, ':'), 1), $keys);
        $names = [];
        foreach (array_chunk($ids, 1000) as $some) {
            foreach (DB::table('odoo_products')->whereIn('connection_id', $this->sources->pluck('connection_id')->unique()->values()->all())->whereIn('odoo_id', $some)->get(['connection_id', 'odoo_id', 'name', 'default_code']) as $r) {
                $names["p:{$r->connection_id}:{$r->odoo_id}"] = $r->name . ($r->default_code ? " ({$r->default_code})" : '');
            }
        }
        $out = [];
        foreach ($keys as $i => $k) $out[$k] = $names[$k] ?? "منتج رقم {$ids[$i]} (لم يُستورد اسمُه)";

        return $out;
    }

    /**
     * السجلاتُ خلف صفٍّ واحد: رصيدُه في كلِّ موقع، وأوامرُ شرائه التي لم تصل.
     *
     * @return array{levels: list<array<string, ?string>>, purchases: list<array<string, mixed>>, vendors: bool}|null null = صنفٌ ليس في هذا الكتاب
     */
    public function records(string $key, bool $vendors): ?array
    {
        if (! isset($this->rows()[$key])) return null;
        [, $connection, $id] = explode(':', $key);
        $levels = DB::table('odoo_stock_levels')->whereIn('odoo_company_id', $this->ids())->whereNull('removed_at')->where('connection_id', $connection)->where('product_odoo_id', (int) $id)
            ->orderByDesc('quantity')->orderBy('odoo_id')->limit(100)->get(['location_name', 'quantity', 'reserved']);
        $open = $this->purchases->isOk() ? $this->open()->where('p.connection_id', $connection)->where('l.product_odoo_id', (int) $id)
            ->when($vendors, fn (Builder $q) => $q->leftJoin('odoo_partners as v', fn ($j) => $j->on('v.connection_id', '=', 'p.connection_id')->on('v.odoo_id', '=', 'p.partner_odoo_id'))->addSelect('v.name as vendor'))
            ->orderBy(DB::raw('coalesce(l.planned_day, p.planned_day, p.order_day)'))->orderBy('p.odoo_id')->orderBy('l.odoo_id')->limit(100)
            ->addSelect(['p.name', 'p.order_day', DB::raw('coalesce(l.planned_day, p.planned_day) as planned'), 'l.quantity', 'l.received'])->get() : collect();
        $n = fn (mixed $v) => $v === null ? null : self::plain(BigDecimal::of((string) $v));

        return ['levels' => $levels->map(fn ($r) => ['location' => $r->location_name, 'quantity' => $n($r->quantity), 'reserved' => $n($r->reserved)])->all(),
            'purchases' => $open->map(fn ($r) => ['name' => $r->name ?: '—', 'day' => substr((string) $r->order_day, 0, 10), 'planned' => $r->planned === null ? null : substr((string) $r->planned, 0, 10),
                'quantity' => $n($r->quantity), 'received' => $n($r->received), 'vendor' => $vendors ? $r->vendor : null])->all(),
            'vendors' => $vendors];
    }

    /** أيّامُ معدّل البيع: لرابط المبيعات خلفه @return array{from: string, to: string}|null */
    public function ratePeriod(?int $days): ?array
    {
        return $days === null || $this->sales->asOf === null ? null : ['from' => CarbonImmutable::parse($this->sales->asOf, 'UTC')->subDays($days - 1)->toDateString(), 'to' => $this->sales->asOf];
    }

    /** @return list<string> */
    private function ids(): array
    {
        return $this->sources->pluck('id')->all();
    }

    /** بلا أصفارٍ زائدة: ١٢ لا ١٢٫٠٠٠٠ */
    public static function plain(?BigDecimal $v): ?string
    {
        return $v === null ? null : (string) $v->strippedOfTrailingZeros()->toScale(max(0, $v->strippedOfTrailingZeros()->getScale()));
    }
}
