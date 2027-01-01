<?php

namespace App\Support\Metrics;

use App\Models\Mirror\OdooCompany;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\MoneySum;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * الاستعلاماتُ وحدها — لا صلاحيةَ هنا ولا حكم: الشركاتُ تصل جاهزةً من `MirrorScope` عبر `SalesMetrics`.
 *
 * - صفٌّ لكلِّ مجموعة، وما كان بعملةٍ أخرى يُفصَّل بيومه كي يُحوَّل بسعره. فعددُ الاستعلامات ثابت.
 * - الجمعُ تامٌّ على المحرّكين: MySQL يجمع `DECIMAL`، وSQLite يجمع أجزاءَ المليون أعداداً صحيحة لأن جمعَه عائم.
 * - ومجموعُ المؤكّدة والعميلُ من `lines_subtotal` على الأمر متى حُسب لكلِّ أوامر الفترة، وإلا فمن البنود. الرقمُ واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/{FactSource,QueryEngine}.php (كُتبت من جديد بلا PostgreSQL)
 */
final class SalesFacts
{
    public const NONE = 'none';

    /** معرّفُ العميل التجاريّ بعد `joinCustomer` */
    public const CUSTOMER = 'coalesce(c.commercial_odoo_id, d.partner_odoo_id)';

    /** @param Collection<int, OdooCompany> $sources */
    public function __construct(private readonly MetricDefinition $metric, private readonly Collection $sources, public readonly string $currency, private readonly CurrencyConverter $converter, private readonly ?string $within = null)
    {
    }

    private function invoiced(): bool
    {
        return $this->metric->key === MetricRegistry::INVOICED;
    }

    /** @var array<string, bool> */
    private array $summed = [];

    /** أحُسب مجموعُ البنود لكلِّ أمرٍ في الفترة؟ واحدٌ بلا مجموعٍ يعيد القراءةَ إلى البنود */
    private function summed(DateRange $range): bool
    {
        return ! $this->invoiced() && ($this->summed[$range->from() . $range->to()] ??= ! $this->documents($range)->whereNull('d.lines_subtotal')->exists());
    }

    /** المستنداتُ الداخلةُ في الرقم في هذه الفترة (الاسمُ المستعار d) */
    public function documents(DateRange $range): Builder
    {
        $day = $this->invoiced() ? 'd.invoice_day' : 'd.order_day';
        $q = DB::table(($this->invoiced() ? 'odoo_invoices' : 'odoo_sales_orders') . ' as d')
            ->whereIn('d.odoo_company_id', $this->sources->pluck('id')->all())->whereNull('d.removed_at')
            // حدٌّ أعلى مفتوح: SQLite يحفظ التاريخَ نصّاً وقد يحمل وقتاً
            ->where($day, '>=', $range->from())->where($day, '<', $range->end->addDay()->toDateString())
            ->when($this->within !== null, fn (Builder $q) => $this->narrow($q, 'channel', (string) $this->within));

        return $this->invoiced()
            ? $q->where('d.state', 'posted')->whereIn('d.move_type', ['out_invoice', 'out_refund'])
            : $q->whereIn('d.state', ['sale', 'done']);
    }

    /** مجموعُ الفترة: بنودُ الأوامر للمؤكّدة، ورؤوسُ المستندات للمفوترة */
    public function total(DateRange $range): MoneySum
    {
        $rows = collect();
        $known = $this->summed[$at = $range->from() . $range->to()] ?? null;
        $day = $this->invoiced() ? 'd.invoice_day' : 'd.order_day';
        // بالعملة واليوم كما هما لا بتعبيرٍ منهما: الفهرسُ يكفيه. ومعه يُعرف أبقي أمرٌ بلا مجموع، فلا يُمسح الفهرسُ مرّتين
        $read = fn (string $amount, Builder $q): Collection => $q->groupBy('d.currency_code', $day)->orderBy('d.currency_code')->orderBy($day)
            ->selectRaw("d.currency_code as g_currency, {$day} as g_day, " . $this->signedSum($amount) . ' as g_amount, sum(case when ' . $amount . ' is null then 1 else 0 end) as untold')->get();
        if ($this->invoiced() || $known !== false) {
            $rows = $read($this->invoiced() ? 'd.amount_untaxed' : 'd.lines_subtotal', $this->documents($range));
            if (! $this->invoiced()) $known = $this->summed[$at] = (int) $rows->sum('untold') === 0;
        }
        if (! $this->invoiced() && $known === false) $rows = $read('l.price_subtotal', $this->joinLines($this->documents($range)));

        return $this->fold($rows)[self::NONE] ?? new MoneySum($this->currency, $this->converter);
    }

    /** مجموعُ كلِّ يومٍ بكلِّ عملة، بالجمع نفسِه الذي يجمع به `total` @return Collection<int, \stdClass> (day, currency, amount) */
    public function days(DateRange $range): Collection
    {
        $q = $this->documents($range);
        $summed = $this->summed($range);
        if (! $this->invoiced() && ! $summed) $this->joinLines($q);
        $day = $this->invoiced() ? 'd.invoice_day' : 'd.order_day';

        return $q->groupBy($day, 'd.currency_code')->orderBy($day)->orderBy('d.currency_code')
            ->selectRaw("{$day} as day, d.currency_code as currency, " . $this->signedSum($this->invoiced() ? 'd.amount_untaxed' : ($summed ? 'd.lines_subtotal' : 'l.price_subtotal')) . ' as amount')->get();
    }

    /**
     * مجاميعُ المجموعات كلِّها (بلا قصٍّ) من البنود.
     *
     * @param  (\Closure(\Closure(): Collection<int, \stdClass>): Collection<int, \stdClass>)|null  $keep  يحفظ الصفوفَ قبل تحويل عملاتها (`Kept`)
     * @return array<string, MoneySum> مفتاحُ المجموعة ⇒ مجموعُها، و`none` لما لا منتجَ له أو لا قناة
     */
    public function groups(DateRange $range, string $by, ?string $only = null, ?\Closure $keep = null): array
    {
        $read = fn (): Collection => $this->groupRows($range, $by, $only);

        return $this->fold($keep === null ? $read() : $keep($read));
    }

    /** @return Collection<int, \stdClass> */
    private function groupRows(DateRange $range, string $by, ?string $only): Collection
    {
        $q = $this->documents($range);
        if ($by === 'customer' && $only === null && $this->summed($range)) return $this->customers($q, null, 'd.lines_subtotal');
        if ($this->fromLines($by)) $this->joinLines($q);
        if ($by === 'customer') return $this->customers($q, $only, $this->fromLines($by) ? 'l.price_subtotal' : 'd.amount_untaxed');
        if ($only !== null) $this->narrow($q, $by, $only);
        [$kind, $id] = $this->dimension($by);

        return $this->sums($q, $this->fromLines($by) ? 'l.price_subtotal' : 'd.amount_untaxed', "d.connection_id as g_connection, {$kind} as g_kind, {$id} as g_id", ['g_connection', 'g_kind', 'g_id']);
    }

    /** الجمعُ بالطرف أوّلاً من الفهرس، ثم يُضمّ الفرعُ إلى أصله: الضمُّ لكلِّ طرفٍ لا لكلِّ بند @return Collection<int, \stdClass> */
    private function customers(Builder $q, ?string $only, string $amount): Collection
    {
        if ($only !== null) $this->narrow($this->joinCustomer($q), 'customer', $only);
        $out = collect();
        // عملةُ العرض لا تُحوَّل، فتُجمع لكلِّ شركةِ مصدرٍ بالطرف وحدَه. المعرّفُ النصيُّ والتعبيرُ في التجميع كانا أكثرَ زمنه
        foreach ($only !== null ? [] : $this->sources as $s) {
            $branches = $this->branches((string) $s->connection_id);
            $foreign = false;
            foreach ((clone $q)->where('d.odoo_company_id', $s->id)->groupBy('d.partner_odoo_id', 'd.currency_code')->orderBy('d.partner_odoo_id')->orderBy('d.currency_code')
                ->selectRaw('d.partner_odoo_id as p, d.currency_code as g_currency, ' . $this->signedSum($amount) . ' as g_amount')->get() as $r) {
                if ((string) $r->g_currency !== $this->currency) {
                    $foreign = true;
                    continue;
                }
                $out->push((object) ['g_connection' => (string) $s->connection_id, 'g_kind' => $r->p === null ? '' : 'c', 'g_id' => $r->p === null ? null : ($branches[(int) $r->p] ?? (int) $r->p), 'g_currency' => $r->g_currency, 'g_day' => null, 'g_amount' => $r->g_amount]);
            }
            $any = ($any ?? false) || $foreign;
        }
        if ($only === null && ! ($any ?? false)) return $out;
        // وما بعملةٍ أخرى يُفصَّل بيومه، ويُجمع للعميل قبل تحويله فلا يُقرَّب مرّتين
        if ($only === null) $q->where('d.currency_code', '<>', $this->currency);
        $by = $this->sums($q, $amount, 'd.connection_id as connection_id, d.partner_odoo_id as partner_odoo_id', ['d.connection_id', 'd.partner_odoo_id'], true);

        return DB::query()->fromSub($by, 'd')->leftJoin('odoo_partners as c', fn ($j) => $j->on('c.connection_id', '=', 'd.connection_id')->on('c.odoo_id', '=', 'd.partner_odoo_id'))
            ->selectRaw("d.connection_id as g_connection, case when d.partner_odoo_id is null then '' else 'c' end as g_kind, " . self::CUSTOMER . ' as g_id, d.g_currency, d.g_day, sum(d.g_amount) as g_amount')
            ->groupBy(['g_connection', 'g_kind', 'g_id', 'd.g_currency', 'd.g_day'])->get()->concat($out)->values();
    }

    /** @var array<string, array<int, int>> */
    private array $branches = [];

    /** الفرعُ وجهةُ الاتصال ⇒ العميلُ التجاريّ، كما في `CUSTOMER`. ومن ليس هنا عميلٌ بنفسه @return array<int, int> */
    public function branches(string $connection): array
    {
        return $this->branches[$connection] ??= DB::table('odoo_partners')->where('connection_id', $connection)->whereNotNull('commercial_odoo_id')->whereColumn('commercial_odoo_id', '<>', 'odoo_id')
            ->orderBy('odoo_id')->pluck('commercial_odoo_id', 'odoo_id')->map(fn ($id) => (int) $id)->all();
    }

    /** أمن البنود يُجمع هذا التفصيل؟ العميلُ على رأس الفاتورة، فمجموعُه من رؤوسها كمجموع الرقم نفسِه */
    public function fromLines(?string $by): bool
    {
        return ! $this->invoiced() || $by === 'product';
    }

    /** العميلُ التجاريّ: الفرعُ وجهةُ الاتصال يُحسبان لأصلهما، داخل الاتصال نفسِه */
    public function joinCustomer(Builder $q): Builder
    {
        return $q->leftJoin('odoo_partners as c', fn ($j) => $j->on('c.connection_id', '=', 'd.connection_id')->on('c.odoo_id', '=', 'd.partner_odoo_id'));
    }

    /** @return array{0: string, 1: string} تعبيرُ النوع والمعرّف — ثابتان لا يدخلهما نصٌّ من الخارج */
    private function dimension(string $by): array
    {
        return match ($by) {
            'product' => ["case when l.product_odoo_id is null then '' else 'p' end", 'l.product_odoo_id'],
            'customer' => ["case when d.partner_odoo_id is null then '' else 'c' end", self::CUSTOMER],   // بعد `joinCustomer`
            default => ["case when d.website_odoo_id is not null then 'w' when d.team_odoo_id is not null then 't' else '' end", 'coalesce(d.website_odoo_id, d.team_odoo_id)'],
        };
    }

    /** يضيّق البنودَ (ومعها `joinCustomer` للعميل) إلى مجموعةٍ واحدة بمفتاحها @throws \InvalidArgumentException */
    public function narrow(Builder $q, string $by, string $key): Builder
    {
        [$kind] = $this->dimension($by);
        if ($key === self::NONE) return $q->whereRaw("{$kind} = ''");
        if (preg_match('/^([pwtc]):([0-9a-f-]{36}):(\d{1,18})$/', $key, $m) !== 1 || ! in_array($m[1], ['product' => ['p'], 'customer' => ['c']][$by] ?? ['w', 't'], true)) {
            throw new \InvalidArgumentException('مجموعةٌ غيرُ معروفة');
        }
        $q->where('d.connection_id', $m[2]);

        return match ($m[1]) {
            'p' => $q->where('l.product_odoo_id', (int) $m[3]),
            'c' => $q->whereRaw(self::CUSTOMER . ' = ?', [(int) $m[3]]),
            'w' => $q->where('d.website_odoo_id', (int) $m[3]),
            default => $q->whereNull('d.website_odoo_id')->where('d.team_odoo_id', (int) $m[3]),
        };
    }

    public function joinLines(Builder $q): Builder
    {
        return $q->join(($this->invoiced() ? 'odoo_invoice_lines' : 'odoo_sales_order_lines') . ' as l', 'l.' . ($this->invoiced() ? 'invoice_id' : 'order_id'), '=', 'd.id')
            ->whereNull('l.removed_at')
            ->where(fn ($w) => $w->whereNull('l.display_type')->orWhereIn('l.display_type', ['', 'product']));   // لا أقسامَ ولا ملاحظات
    }

    /** المبلغُ بإشارته: المرتجعُ مخزونٌ موجباً ويُطرح */
    public function signedSum(string $column): string
    {
        $one = self::summable($column);

        return $this->invoiced() ? "sum(case when d.move_type = 'out_refund' then -({$one}) else {$one} end)" : "sum({$one})";
    }

    /** ما يُجمع تامّاً على المحرّكين، ويقرؤه `exact` */
    public static function summable(string $expression): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "cast(round(({$expression}) * 1000000) as integer)" : $expression;
    }

    public static function exact(mixed $sum): BigDecimal
    {
        if ($sum === null) return BigDecimal::zero();

        return is_int($sum) ? BigDecimal::ofUnscaledValue($sum, 6) : BigDecimal::of((string) $sum);
    }

    /** @return ($query is true ? Builder : Collection<int, \stdClass>) */
    private function sums(Builder $q, string $amount, string $extra = '', array $groupBy = [], bool $query = false): Builder|Collection
    {
        $day = $this->invoiced() ? 'd.invoice_day' : 'd.order_day';

        $q->selectRaw(($extra !== '' ? $extra . ', ' : '') . "d.currency_code as g_currency, case when d.currency_code = ? then null else {$day} end as g_day, " . $this->signedSum($amount) . ' as g_amount', [$this->currency])
            ->groupBy([...$groupBy, 'g_currency', 'g_day']);

        return $query ? $q : $q->get();
    }

    /** @param Collection<int, \stdClass> $rows @return array<string, MoneySum> */
    private function fold(Collection $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $key = ($r->g_kind ?? '') === '' ? self::NONE : "{$r->g_kind}:{$r->g_connection}:{$r->g_id}";
            $out[$key] ??= new MoneySum($this->currency, $this->converter);
            $out[$key]->add(self::exact($r->g_amount), (string) $r->g_currency, substr((string) $r->g_day, 0, 10));
        }

        return $out;
    }

    /**
     * أسماءُ المجموعات المعروضة وحدها — استعلامٌ واحد مهما كان عددُها.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public function labels(string $by, array $keys): array
    {
        $ids = ['p' => [], 'w' => [], 't' => [], 'c' => []];
        foreach ($keys as $k) if (preg_match('/^([pwtc]):(.{36}):(\d+)$/', $k, $m) === 1) $ids[$m[1]][] = (int) $m[3];
        $out = [];
        if ($ids['p'] !== []) {
            // الاتصالُ الواحدُ قد يجمع شركات: لا يُسمّى إلا منتجٌ له بندٌ في شركات السؤال نفسِها
            $sold = fn (string $table) => fn ($w) => $w->selectRaw('1')->from($table . ' as s')->whereColumn('s.product_odoo_id', 'odoo_products.odoo_id')
                ->whereColumn('s.connection_id', 'odoo_products.connection_id')->whereIn('s.odoo_company_id', $this->sources->pluck('id')->all());
            foreach (DB::table('odoo_products')->whereIn('connection_id', $this->connections())->whereIn('odoo_id', $ids['p'])
                ->where(fn ($w) => $w->whereExists($sold('odoo_sales_order_lines'))->orWhereExists($sold('odoo_invoice_lines')))->get(['connection_id', 'odoo_id', 'name', 'default_code']) as $r) {
                $out["p:{$r->connection_id}:{$r->odoo_id}"] = $r->name . ($r->default_code ? " ({$r->default_code})" : '');
            }
        }
        if ($ids['c'] !== []) {
            // المفاتيحُ من مستندات السؤال نفسِها؛ ومن يحمل مفتاحاً من رابطٍ يتحقّق من مستنداته قبل أن يسأل عن اسمه
            foreach (array_chunk($ids['c'], 1000) as $some) {
                foreach (DB::table('odoo_partners')->whereIn('connection_id', $this->connections())->whereIn('odoo_id', $some)->get(['connection_id', 'odoo_id', 'name']) as $r) {
                    $out["c:{$r->connection_id}:{$r->odoo_id}"] = (string) $r->name;
                }
            }
        }
        foreach (['w' => 'website', 't' => 'team'] as $kind => $col) {
            if ($ids[$kind] === []) continue;
            // الاسمُ قد يتغيّر بين الأوامر: يُؤخذ أحدثُ ما كُتب في شركات السؤال نفسِها
            $rows = DB::table('odoo_sales_orders')->whereIn('odoo_company_id', $this->sources->pluck('id')->all())->whereIn("{$col}_odoo_id", $ids[$kind])->whereNotNull("{$col}_name")
                ->groupBy('connection_id', "{$col}_odoo_id", "{$col}_name")->orderByRaw('max(order_day), ' . "{$col}_name")
                ->get(['connection_id', "{$col}_odoo_id as oid", "{$col}_name as name"]);
            foreach ($rows as $r) $out["{$kind}:{$r->connection_id}:{$r->oid}"] = (string) $r->name;
        }
        $names = [];
        foreach ($keys as $k) {
            $names[$k] = match (true) {
                $k === self::NONE => ['product' => 'بلا منتج', 'customer' => 'بلا عميل'][$by] ?? 'بلا قناة',
                isset($out[$k]) => $out[$k],
                default => ['p' => 'منتج', 'w' => 'موقع', 't' => 'فريق', 'c' => 'عميل'][$k[0]] . ' رقم ' . substr((string) strrchr($k, ':'), 1) . ' (لم يُستورد اسمُه)',
            };
        }

        return $names;
    }

    /** @return list<string> */
    private function connections(): array
    {
        return $this->sources->pluck('connection_id')->unique()->values()->all();
    }
}
