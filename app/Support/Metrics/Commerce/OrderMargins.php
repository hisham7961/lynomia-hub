<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Money\Percent;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **كم بقي من كلِّ أمر بيعٍ بعد تكلفته** — من تكلفة الوحدة التي كتبها أودو على البند يومَ البيع، لا من تكلفة الصنف اليوم.
 *
 * - أوامرُ المبيعات المؤكّدة نفسُها (`SalesFacts`)، فمبيعاتُها مبيعاتُ شاشة المبيعات.
 * - بندٌ بلا تكلفةٍ يجعل أمرَه **ناقصاً**: لا هامشَ له، ولا يدخل في مجموع الهوامش، ويُعدّ وحدَه بمبلغه. وصفرُ أودو
 *   «لم تُسجَّل تكلفة» لا «بلا تكلفة»: هو ما يكتبه لصنفٍ لم يُدخل أحدٌ تكلفتَه.
 * - وخصمٌ مكتوبٌ بنداً بالسالب لا بضاعةَ فيه فلا يُسأل عن تكلفته، وما كميّتُه صفرٌ كذلك.
 * - كلُّ أمرٍ بعملته، ولا تُجمع عملتان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Commerce/CommercialAudit.php (تكلفةُ البند من `purchase_price`)
 */
final class OrderMargins
{
    public const FEATURE = 'commerce.order_margin';
    /** أصنافٌ لا أوامر: كلُّ ما خسر منها (`losers`) */
    public const ITEMS = 'items';
    public const SHOW = ['all' => 'كلُّ الأوامر', 'loss' => 'بيعت بأقلَّ من تكلفتها', 'missing' => 'ناقصةُ التكلفة', self::ITEMS => 'أصنافٌ بيعت بأقلَّ من تكلفتها'];
    public const DEFINITION = 'أوامرُ البيع المؤكّدة قبل الضريبة، ناقصاً تكلفةَ كلِّ بندٍ كما كتبها أودو عليه يومَ البيع. وأمرٌ فيه بندٌ بلا تكلفةٍ ناقصٌ لا يُحسب له هامش.';

    /** لماذا لا يرى هذا القارئُ الهوامش؟ التكلفةُ تُحجب بحقليها في «الباقات» و«الخدمات» كما في مركز التسعير */
    public static function denied(?User $u): ?string
    {
        if (($why = MirrorScope::denied($u)) !== null) return $why;
        if (! hub_can($u, 'plans', 'v')) return 'لا تملك رؤيةَ الباقات والتسعير';

        return FieldMask::hidden('plans', 'unitCost', $u) || FieldMask::hidden('services', 'cost', $u) ? 'التكلفةُ محجوبةٌ عن دورك' : null;
    }

    /** @param list<string>|null $only @return list<string> */
    public static function companyIds(?User $u, ?array $only = null): array
    {
        return self::denied($u) !== null ? [] : CompanyFeatures::onlyEnabled(self::FEATURE, MirrorScope::hubCompanies($u, $only));
    }

    /**
     * @return array{state: string, reason: ?string, period: ?array<string, mixed>, notes: list<string>, complete_through: ?string, currency: ?string, sums: list<array<string, mixed>>, refunds: ?list<array{currency: string, amount: string, documents: int}>, rows: list<array<string, mixed>>, count: int}
     */
    public static function read(User $u, string $companyId, DateRange $range, string $show = 'all', int $page = 1, int $per = 50, ?string $only = null): array
    {
        $none = ['state' => Unavailable::NOT_PERMITTED, 'reason' => self::denied($u), 'period' => null, 'notes' => [], 'complete_through' => null, 'currency' => null, 'sums' => [], 'refunds' => null, 'rows' => [], 'count' => 0];
        if (self::companyIds($u, [$companyId]) === []) return ['reason' => $none['reason'] ?? 'هامشُ أوامر البيع غيرُ مفعَّلٍ لهذه الشركة'] + $none;

        // الفترةُ وحداثتُها من سؤال المبيعات نفسِه. وعملةٌ بلا سعر صرفٍ لا توقف هذا: لا تُحوَّل هنا عملة
        $a = SalesMetrics::compare($u, new SalesQuestion(MetricRegistry::CONFIRMED, $companyId, $range->from(), $range->to(), DateRange::PREVIOUS, null, 8, $range->kind));
        $said = $a->toArray();
        if ($a->current === null && $a->state !== Unavailable::MISSING_EXCHANGE_RATE) return ['state' => $a->state, 'reason' => $said['reason'], 'period' => $said['period'], 'complete_through' => $said['complete_through']] + $none;
        $out = ['state' => 'ok', 'reason' => null, 'period' => $said['period'], 'complete_through' => $said['complete_through'], 'currency' => $a->currency];
        $period = $a->period ?? $range;
        if (! hub_has_col('odoo_sales_order_lines', 'unit_cost')) return ['state' => Unavailable::NEVER_SYNCED, 'reason' => 'لم تُشغَّل هجرةُ هذه الميزة بعد'] + $out + $none;

        $sources = MirrorScope::sources($u, [$companyId]);
        $facts = new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), $sources, (string) $a->currency, new CurrencyConverter(new HubExchangeRates()));
        $orders = fn (): Builder => DB::query()->fromSub(self::orders($facts, $period), 'o');
        $sums = $orders()->groupBy('o.currency')->orderByRaw('case when o.currency = ? then 0 else 1 end', [$a->currency])->orderBy('o.currency')
            ->selectRaw('o.currency, count(*) as orders, sum(o.revenue) as revenue, sum(case when o.missing = 0 then o.revenue else 0 end) as whole_revenue, sum(case when o.missing = 0 then o.cost else 0 end) as cost, '
                . 'sum(case when o.missing = 0 then 0 else 1 end) as incomplete, sum(case when o.missing = 0 then 0 else o.revenue end) as incomplete_revenue, sum(case when o.sold_unknown = 0 and o.sold_goods > 0 and o.sold_cost > o.sold_for then 1 else 0 end) as losing, max(o.said) as said')->get();

        $list = match ($show) {
            'loss' => self::losing($orders()),
            'missing' => $orders()->where('o.missing', '>', 0),
            default => $orders(),
        };
        if ($only !== null) $list->where('o.currency', $only);
        $notes = array_values(array_filter($said['notes'], fn (string $n) => ! str_contains($n, 'فترةُ المقارنة') && ! str_contains($n, 'حُوّلت')));
        if ($sums->isNotEmpty() && (int) $sums->max('said') === 0) $notes[] = 'لا تكلفةَ على أيّ بندٍ في هذه الفترة: تطبيقُ «هامش المبيعات» غيرُ مثبّتٍ في أودو، أو لم يُعَد استيرادُ البنود منذ فُعّلت القراءة.';

        return ['notes' => $notes, 'refunds' => self::refunds($facts, $sources, $period), 'sums' => $sums->map(self::sum(...))->all(), 'count' => (clone $list)->count(), 'rows' => self::rows($u, $list->orderByDesc('o.day')->orderByDesc('o.odoo_id')->orderBy('o.id')->forPage($page, $per)->get()->all())] + $out;
    }

    /**
     * المرتجعُ المرحَّلُ في الأيام نفسِها بعملته. يُقال بجانب الهامش ولا يُطرح منه: أودو لا يقول هنا أيَّ أمرٍ رُدّ.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Mirror\OdooCompany>  $sources
     * @return list<array{currency: string, amount: string, documents: int}>|null null = لا يُعرف: لم يُستورد من الفواتير ما يغطّي هذه الأيام
     */
    private static function refunds(SalesFacts $facts, \Illuminate\Support\Collection $sources, DateRange $period): ?array
    {
        $c = Coverage::of($sources, ['invoices']);
        if (! $c->isOk() || $c->asOf < $period->to() || $c->since === null || $c->since > $period->from()) return null;
        $docs = new SalesFacts(MetricRegistry::get(MetricRegistry::INVOICED), $sources, $facts->currency, new CurrencyConverter(new HubExchangeRates()));

        return array_values($docs->documents($period)->where('d.move_type', 'out_refund')->groupBy('d.currency_code')->orderBy('d.currency_code')
            ->selectRaw('d.currency_code as currency, count(*) as n, sum(' . SalesFacts::summable('d.amount_untaxed') . ') as amount')->get()
            ->map(fn (\stdClass $r) => ['currency' => (string) $r->currency, 'amount' => self::text(SalesFacts::exact($r->amount), $r->currency), 'documents' => (int) $r->n])->all());
    }

    /** الأوامرُ في فترةٍ لعملٍ بلا قارئ (تدقيقُ الدفاتر). بقاعدة هذه الشاشة نفسِها: ما خسر هنا خسر هناك @param Collection<int, OdooCompany> $sources */
    public static function behind(Collection $sources, DateRange $range): Builder
    {
        return DB::query()->fromSub(self::orders(new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), $sources, 'KWD', new CurrencyConverter(new HubExchangeRates())), $range), 'o');
    }

    /**
     * ما بيع بأقلَّ من تكلفته: ما خرج وحدَه بثمنه. وردُّ ما بيع بربحٍ مبلغُه وتكلفتُه سالبان، فتكلفتُه «أكبر» وليس بيعاً بخسارة.
     */
    public static function losing(Builder $orders): Builder
    {
        return $orders->where('o.sold_unknown', 0)->where('o.sold_goods', '>', 0)->whereColumn('o.sold_cost', '>', 'o.sold_for');
    }

    /** ما يُرسم من الأصناف: الأكثرُ مبيعاً، ومعها ما خسر من سواها فلا يُسكت عنه */
    public const PRODUCTS = 40;
    private const LOSERS = 10;

    /**
     * الأصنافُ بمبيعها وهامشها بعملةٍ واحدة (عملةُ الشركة، أو `$currency` ممّا في `sums`): محورٌ واحدٌ لا يحمل عملتين. و`loose` بنودٌ بلا صنفٍ في أودو.
     * من البنود التي قرأها `read` نفسُها. وبندٌ بلا تكلفةٍ يجعل صنفَه بلا هامش.
     *
     * @param  array<string, mixed>  $read  ناتجُ `read` لهذا القارئ وهذه الشركة
     * @return array{currency: string, items: list<array{key: string, name: string, revenue: string, cost: ?string, margin: ?string, pct: ?string, loss: bool, missing: int}>, more: int, losing: int, loose: int}|null  `losing` ممّا لم يُذكر
     */
    public static function products(User $u, string $companyId, array $read, ?string $currency = null): ?array
    {
        $there = array_column($read['sums'], 'currency');
        $currency = (string) (array_values(array_intersect([$currency, $read['currency'], ...$there], $there))[0] ?? $read['currency']);
        if (($all = self::grouped($u, $companyId, $read, $currency)) === null) return null;
        $rows = $all()->orderByDesc('p.revenue')->orderBy('p.connection_id')->orderBy('p.product_odoo_id')->limit(self::PRODUCTS)->get();
        $id = fn (\stdClass $r) => "p:{$r->connection_id}:{$r->product_odoo_id}";
        $have = $rows->keyBy($id);
        $losing = self::losingProducts($all(), $currency)->limit(self::PRODUCTS + self::LOSERS)->get()
            ->reject(fn (\stdClass $r) => $have->has($id($r)))->take(self::LOSERS);
        $rows = $rows->concat($losing)->values();
        $n = $all()->selectRaw('count(*) as products, coalesce(sum(case when p.missing = 0 and p.cost > p.revenue and p.sold_goods > 0 and p.sold_cost > p.sold_for then 1 else 0 end), 0) as losing')->sole();
        $items = self::items($rows);

        return ['currency' => $currency, 'more' => max(0, (int) $n->products - count($items)), 'losing' => max(0, (int) $n->losing - count(array_filter($items, fn (array $x) => $x['loss']))), 'items' => $items,
            'loose' => self::loose($u, $companyId, $read, $currency)];
    }

    /**
     * كلُّ الأصناف التي بيعت بأقلَّ من تكلفتها **بكلِّ عملة**: عملةُ الشركة أوّلاً ثمّ غيرُها، والأشدُّ خسارةً أوّلاً في كلٍّ منها. لا يُجمع صنفٌ بعملتين.
     *
     * @param  array<string, mixed>  $read
     * @return array{items: list<array<string, mixed>>, count: int, loose: int}
     */
    public static function losers(User $u, string $companyId, array $read, int $page = 1, int $per = 50): array
    {
        if (($all = self::grouped($u, $companyId, $read)) === null) return ['items' => [], 'count' => 0, 'loose' => 0];

        return ['items' => self::items(self::losingProducts($all(), (string) $read['currency'])->forPage($page, $per)->get()), 'count' => self::losingProducts($all(), (string) $read['currency'])->count(),
            'loose' => self::loose($u, $companyId, $read)];
    }

    /** صنفٌ بعملةٍ في كلِّ صفّ. و`$currency` لعملةٍ وحدَها @param array<string, mixed> $read @return (\Closure(): Builder)|null */
    private static function grouped(User $u, string $companyId, array $read, ?string $currency = null): ?\Closure
    {
        if ($read['state'] !== 'ok' || $read['sums'] === [] || self::companyIds($u, [$companyId]) === []) return null;

        return fn (): Builder => DB::query()->fromSub(self::measured(self::lines($u, $companyId, $read, $currency)->whereNotNull('l.product_odoo_id')
            ->groupBy('d.connection_id', 'l.product_odoo_id', 'd.currency_code')->selectRaw('d.connection_id, l.product_odoo_id, d.currency_code as currency')), 'p');
    }

    /** بنودُ الفترة التي قرأها `read` @param array<string, mixed> $read */
    private static function lines(User $u, string $companyId, array $read, ?string $currency): Builder
    {
        $facts = new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), MirrorScope::sources($u, [$companyId]), (string) $read['currency'], new CurrencyConverter(new HubExchangeRates()));
        $q = $facts->joinLines($facts->documents(DateRange::of($read['period']['from'], $read['period']['to'], 'days')));

        return $currency === null ? $q : $q->where('d.currency_code', $currency);
    }

    /** بنودُ بضاعةٍ لم يُكتب صنفُها: لا تُنسب إلى صنف، فلا يُسكت عنها @param array<string, mixed> $read */
    private static function loose(User $u, string $companyId, array $read, ?string $currency = null): int
    {
        return self::lines($u, $companyId, $read, $currency)->whereNull('l.product_odoo_id')->whereRaw(self::GOODS)->count();
    }

    private static function losingProducts(Builder $products, string $first): Builder
    {
        // وصنفٌ لم يكن منه إلا ردٌّ مبلغُه وتكلفتُه سالبان: ليس بيعاً بخسارة
        return $products->where('p.missing', 0)->whereColumn('p.cost', '>', 'p.revenue')->where('p.sold_goods', '>', 0)->whereColumn('p.sold_cost', '>', 'p.sold_for')->orderByRaw('case when p.currency = ? then 0 else 1 end', [$first])->orderBy('p.currency')->orderByRaw('p.cost - p.revenue desc')->orderBy('p.connection_id')->orderBy('p.product_odoo_id');
    }

    /** @param Collection<int, \stdClass> $rows @return list<array{key: string, name: string, revenue: string, missing: int, cost: ?string, margin: ?string, pct: ?string, loss: bool, currency: string}> */
    private static function items(Collection $rows): array
    {
        $id = fn (\stdClass $r) => "p:{$r->connection_id}:{$r->product_odoo_id}";
        $names = DB::table('odoo_products')->whereIn('connection_id', $rows->pluck('connection_id')->unique()->all())->whereIn('odoo_id', $rows->pluck('product_odoo_id')->unique()->all())
            ->get(['connection_id', 'odoo_id', 'name'])->mapWithKeys(fn (\stdClass $p) => ["p:{$p->connection_id}:{$p->odoo_id}" => (string) $p->name]);

        return array_values($rows->map(fn (\stdClass $r) => ['key' => $id($r), 'name' => $names[$id($r)] ?? 'صنفٌ رقمُه ' . $r->product_odoo_id,
            'currency' => (string) $r->currency, 'revenue' => self::text(SalesFacts::exact($r->revenue), $r->currency), 'missing' => (int) $r->missing]
            + self::margin(SalesFacts::exact($r->revenue), SalesFacts::exact($r->cost), $r->currency, (int) $r->missing === 0, self::soldBelow($r)))->all());
    }

    /**
     * أمرٌ في كلِّ صفّ: مبيعُه، وتكلفةُ ما عُرفت تكلفتُه، وعددُ بنوده بلا تكلفة. و`sold_*` ما خرج منه بلا ما رُدّ فيه، و`stock_missing`
     * ما نقصته التكلفةُ من غير الخدمات وما لا يُخزَّن: هذه لا يُدخل أحدٌ تكلفتَها عادة.
     */
    private static function orders(SalesFacts $facts, DateRange $range): Builder
    {
        return self::measured($facts->joinLines($facts->documents($range))
            ->groupBy('d.id', 'd.odoo_id', 'd.name', 'd.order_day', 'd.currency_code', 'd.connection_id', 'd.partner_odoo_id', 'd.odoo_company_id')
            ->selectRaw('d.id, d.odoo_id, d.name, d.order_day as day, d.currency_code as currency, d.connection_id, d.partner_odoo_id, d.odoo_company_id, count(*) as line_count, max(case when l.unit_cost is null then 0 else 1 end) as said'));
    }

    /** بندُ بضاعة: لا خصمٌ مكتوبٌ بنداً ولا كميّةٌ صفر */
    private const GOODS = '(l.quantity <> 0 and not (l.price_subtotal < 0 and l.quantity > 0))';

    /** مبيعُ المجموعة وتكلفتُها وعددُ بنودها بلا تكلفة: قاعدةٌ واحدةٌ للأمر وللصنف */
    private static function measured(Builder $q): Builder
    {
        $goods = self::GOODS;
        $money = fn (string $x) => SalesFacts::summable($x);

        $kept = '1';
        if (hub_has_col('odoo_products', 'stockable')) {
            $q->leftJoin('odoo_products as k', fn (\Illuminate\Database\Query\JoinClause $j) => $j->on('k.connection_id', '=', 'l.connection_id')->on('k.odoo_id', '=', 'l.product_odoo_id'));
            $kept = 'coalesce(k.stockable, 1)';
        }

        return $q->selectRaw("sum({$money('l.price_subtotal')}) as revenue, sum(case when {$goods} then {$money('round(l.quantity * coalesce(l.unit_cost, 0), 6)')} else 0 end) as cost, "
            . "sum(case when {$goods} and coalesce(l.unit_cost, 0) = 0 then 1 else 0 end) as missing, sum(case when {$goods} and coalesce(l.unit_cost, 0) = 0 then {$money('l.price_subtotal')} else 0 end) as unknown_revenue, "
            . "sum(case when {$goods} and coalesce(l.unit_cost, 0) = 0 and {$kept} <> 0 then 1 else 0 end) as stock_missing, sum(case when {$goods} and l.quantity > 0 then 1 else 0 end) as sold_goods, sum(case when {$goods} and l.quantity > 0 and coalesce(l.unit_cost, 0) = 0 then 1 else 0 end) as sold_unknown, "
            . "sum(case when l.quantity < 0 then 0 else {$money('l.price_subtotal')} end) as sold_for, sum(case when {$goods} and l.quantity > 0 then {$money('round(l.quantity * coalesce(l.unit_cost, 0), 6)')} else 0 end) as sold_cost");
    }

    /** @return array<string, mixed> */
    private static function sum(\stdClass $r): array
    {
        $x = fn (string $k) => SalesFacts::exact($r->{$k});
        $whole = (int) $r->orders - (int) $r->incomplete;

        return ['currency' => (string) $r->currency, 'orders' => (int) $r->orders, 'revenue' => self::text($x('revenue'), $r->currency), 'whole' => $whole, 'whole_revenue' => self::text($x('whole_revenue'), $r->currency),
            'incomplete' => (int) $r->incomplete, 'incomplete_revenue' => self::text($x('incomplete_revenue'), $r->currency), 'losing' => (int) $r->losing]
            + self::margin($x('whole_revenue'), $x('cost'), $r->currency, $whole > 0);
    }

    /** @param list<\stdClass> $rows @return list<array<string, mixed>> */
    private static function rows(User $u, array $rows): array
    {
        $names = [];
        if ($rows !== [] && MirrorScope::seesCustomers($u)) {
            foreach (DB::table('odoo_partners')->whereIn('connection_id', array_unique(array_column($rows, 'connection_id')))->whereIn('odoo_id', array_values(array_unique(array_filter(array_column($rows, 'partner_odoo_id')))))
                ->get(['connection_id', 'odoo_id', 'name']) as $p) $names["{$p->connection_id}:{$p->odoo_id}"] = (string) $p->name;
        }

        return array_map(fn (\stdClass $r) => ['id' => (string) $r->id, 'name' => (string) ($r->name ?: '—'), 'day' => substr((string) $r->day, 0, 10), 'customer' => $names["{$r->connection_id}:{$r->partner_odoo_id}"] ?? null,
            'currency' => (string) $r->currency, 'revenue' => self::text(SalesFacts::exact($r->revenue), $r->currency), 'lines' => (int) $r->line_count, 'missing' => (int) $r->missing]
            + self::margin(SalesFacts::exact($r->revenue), SalesFacts::exact($r->cost), $r->currency, (int) $r->missing === 0, self::soldBelow($r)), $rows);
    }

    /** أما خرج منه بيع بأقلَّ من تكلفته؟ والردُّ وحدَه ليس بيعاً */
    private static function soldBelow(\stdClass $r): bool
    {
        return (int) $r->sold_goods > 0 && SalesFacts::exact($r->sold_cost)->isGreaterThan(SalesFacts::exact($r->sold_for));
    }

    /** `loss` من المبلغين كما هما لا من مقرَّبهما @return array{cost: ?string, margin: ?string, pct: ?string, loss: bool} مجهولةٌ حين تنقص التكلفة. و`pct` وحدَها `null`: لا مبيعَ تُنسب إليه */
    private static function margin(BigDecimal $revenue, BigDecimal $cost, ?string $currency, bool $known, bool $below = true): array
    {
        if (! $known) return ['cost' => null, 'margin' => null, 'pct' => null, 'loss' => false];
        $left = $revenue->minus($cost);

        return ['cost' => self::text($cost, $currency), 'margin' => self::text($left, $currency), 'pct' => $revenue->isPositive() ? Percent::of($left, $revenue) : null, 'loss' => $below && $left->isNegative()];
    }

    /** بمنازل العملة. وعملةٌ لا تُعرف منازلُها تُكتب كما وردت */
    private static function text(BigDecimal $v, ?string $currency): string
    {
        return CurrencyCode::iso($currency) === null ? (string) $v->strippedOfTrailingZeros() : Money::of($v, $currency)->toString();
    }
}
