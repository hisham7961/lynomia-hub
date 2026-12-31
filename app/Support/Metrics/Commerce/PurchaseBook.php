<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MoneySum;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **ممّن نشتري، وبكم** — من أوامر الشراء المؤكّدة المستوردة، قبل الضريبة وبيوم الأمر. لا صلاحيةَ هنا: الشركاتُ تصل جاهزةً من `MirrorScope`.
 *
 * والمورّدُ بأصله التجاريّ. والسعرُ ما دُفع في البند مقسوماً على كميّته بوحدة الصنف: فالخصمُ داخلٌ فيه، وصندوقٌ وحبّةٌ لا يُقارنان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/SupplierPriceIncrease.php (الجمعُ كُتب من جديد)
 */
final readonly class PurchaseBook
{
    /** المورّدُ بأصله بعد الضمّ إلى `odoo_partners` */
    private const VENDOR = 'coalesce(c.commercial_odoo_id, d.partner_odoo_id)';

    public ?string $currency;

    /** @param Collection<int, OdooCompany> $sources */
    public function __construct(private Collection $sources)
    {
        $this->currency = SalesMetrics::currencyOf($sources);
    }

    /** أوامرُ الشراء المؤكّدة في فترة (d)، وأصلُ المورّد (c) */
    private function orders(DateRange $range): Builder
    {
        return DB::table('odoo_purchase_orders as d')->leftJoin('odoo_partners as c', fn ($j) => $j->on('c.connection_id', '=', 'd.connection_id')->on('c.odoo_id', '=', 'd.partner_odoo_id'))
            ->whereIn('d.odoo_company_id', $this->sources->pluck('id')->all())->whereNull('d.removed_at')->whereIn('d.state', ['purchase', 'done'])
            ->where('d.order_day', '>=', $range->from())->where('d.order_day', '<', Ledger::after($range->to()));
    }

    /** ما اشتُري من كلِّ مورّد، بعملة الشركة @return array<string, MoneySum> بمفتاحه `اتصال:رقم`، و`none` لما لا مورّدَ له */
    public function byVendor(DateRange $range): array
    {
        $out = [];
        foreach ($this->orders($range)->groupBy('conn', 'vendor', 'cur', 'day')->orderBy('conn')->orderBy('vendor')->orderBy('cur')->orderBy('day')
            ->selectRaw('d.connection_id as conn, ' . self::VENDOR . ' as vendor, d.currency_code as cur, d.order_day as day, sum(' . SalesFacts::summable('d.amount_untaxed') . ') as amount')->get() as $r) {
            $key = $r->vendor === null ? SalesFacts::NONE : $r->conn . ':' . (int) $r->vendor;
            ($out[$key] ??= $this->sum())->add(SalesFacts::exact($r->amount), (string) $r->cur, substr((string) $r->day, 0, 10));
        }

        return $out;
    }

    public function sum(): MoneySum
    {
        return new MoneySum((string) $this->currency, new CurrencyConverter(new HubExchangeRates()));
    }

    /**
     * متوسّطُ ما دُفع للوحدة، لكلِّ مورّدٍ وصنفٍ وعملة. وما بلا ثمنٍ أو بلا كميّةٍ لا يدخل، وما لا تُحوَّل وحدتُه يُسقط زوجَه كلَّه ويُعدّ.
     *
     * @return array{pairs: array<string, array{paid: BigDecimal, quantity: BigDecimal, price: BigDecimal, currency: string}>, mixed: list<string>} المفتاحُ `اتصال:مورّد:صنف:عملة`
     */
    public function prices(DateRange $range): array
    {
        $rows = $this->orders($range)->join('odoo_purchase_order_lines as l', 'l.purchase_id', '=', 'd.id')->whereNull('l.removed_at')->whereNotNull('l.product_odoo_id')
            ->where('l.quantity', '>', 0)->where('l.price_subtotal', '>', 0)->whereNotNull('d.partner_odoo_id')
            ->leftJoin('odoo_products as p', fn ($j) => $j->on('p.connection_id', '=', 'd.connection_id')->on('p.odoo_id', '=', 'l.product_odoo_id'))
            ->groupBy('conn', 'vendor', 'product', 'cur', 'uom', 'unit')->orderBy('conn')->orderBy('vendor')->orderBy('product')->orderBy('cur')->orderBy('uom')
            ->selectRaw('d.connection_id as conn, ' . self::VENDOR . ' as vendor, l.product_odoo_id as product, d.currency_code as cur, l.uom_odoo_id as uom, p.uom_odoo_id as unit, sum('
                . SalesFacts::summable('l.price_subtotal') . ') as paid, sum(' . SalesFacts::summable('l.quantity') . ') as quantity')->get();
        $units = new Units($this->sources->pluck('connection_id')->unique()->values()->all());
        $sums = $mixed = [];
        foreach ($rows as $r) {
            $key = "{$r->conn}:" . (int) $r->vendor . ':' . (int) $r->product . ':' . strtoupper((string) $r->cur);
            $quantity = $units->convert((string) $r->conn, SalesFacts::exact($r->quantity), $r->uom === null ? null : (int) $r->uom, $r->unit === null ? null : (int) $r->unit);
            if ($quantity === null) $mixed[$key] = true;
            else $sums[$key] = ['paid' => ($sums[$key]['paid'] ?? BigDecimal::zero())->plus(SalesFacts::exact($r->paid)), 'quantity' => ($sums[$key]['quantity'] ?? BigDecimal::zero())->plus($quantity), 'currency' => strtoupper((string) $r->cur)];
        }
        $pairs = [];
        foreach (array_diff_key($sums, $mixed) as $key => $x) if ($x['quantity']->isPositive()) $pairs[$key] = $x + ['price' => $x['paid']->dividedBy($x['quantity'], 6, RoundingMode::HalfUp)];

        return ['pairs' => $pairs, 'mixed' => array_map('strval', array_keys($mixed))];
    }

    /** @param list<string> $keys `اتصال:رقم` @return array<string, string> */
    public function vendors(array $keys): array
    {
        return $this->named('odoo_partners', $keys, 'مورّد');
    }

    /** @param list<string> $keys `اتصال:رقم` @return array<string, string> */
    public function products(array $keys): array
    {
        return $this->named('odoo_products', $keys, 'صنف');
    }

    /**
     * بنودُ الشراء من مورّدٍ (ومن صنفٍ بعينه) خلف رقم، الأحدثُ أوّلاً.
     *
     * @return LengthAwarePaginator<int, array{order: string, day: string, item: string, quantity: string, unit: ?string, price: ?string, amount: string, currency: string}>
     */
    public function lines(DateRange $range, string $connection, int $vendor, ?int $product, int $page = 1, int $per = 12): LengthAwarePaginator
    {
        $q = $this->orders($range)->where('d.connection_id', $connection)->whereRaw(self::VENDOR . ' = ?', [$vendor])->join('odoo_purchase_order_lines as l', 'l.purchase_id', '=', 'd.id')->whereNull('l.removed_at')
            ->when($product !== null, fn ($w) => $w->where('l.product_odoo_id', $product));
        $n = (clone $q)->count();
        $units = DB::table('odoo_uoms')->where('connection_id', $connection)->pluck('name', 'odoo_id');
        $rows = $q->orderByDesc('d.order_day')->orderByDesc('d.odoo_id')->orderBy('l.odoo_id')->forPage($page, $per)->get(['d.name as order', 'd.order_day as day', 'l.name as item', 'l.quantity', 'l.uom_odoo_id as uom', 'l.price_subtotal as amount', 'd.currency_code as cur']);

        return new LengthAwarePaginator($rows->map(function ($r) use ($units) {
            [$quantity, $amount] = [BigDecimal::of((string) $r->quantity), BigDecimal::of((string) $r->amount)];

            return ['order' => (string) ($r->order ?: '—'), 'day' => substr((string) $r->day, 0, 10), 'item' => (string) ($r->item ?: '—'), 'quantity' => self::plain($quantity),
                'unit' => $r->uom === null ? null : ($units[$r->uom] ?? null), 'price' => $quantity->isPositive() ? (string) $amount->dividedBy($quantity, 6, RoundingMode::HalfUp) : null, 'amount' => (string) $amount->toScale(6, RoundingMode::HalfUp), 'currency' => strtoupper((string) $r->cur)];
        })->all(), $n, $per, $page);
    }

    /** كميّةٌ بثلاث منازلَ على الأكثر، بلا أصفارٍ في آخرها */
    public static function plain(BigDecimal $quantity): string
    {
        return (string) $quantity->toScale(3, RoundingMode::HalfUp)->strippedOfTrailingZeros();
    }

    /** @param list<string> $keys @return array<string, string> */
    private function named(string $table, array $keys, string $what): array
    {
        $ids = array_map(fn (string $k) => (int) substr($k, strpos($k, ':') + 1), $keys);
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $some) {
            foreach (DB::table($table)->whereIn('connection_id', $this->sources->pluck('connection_id')->unique()->values()->all())->whereIn('odoo_id', $some)->get(['connection_id', 'odoo_id', 'name']) as $r) $found["{$r->connection_id}:{$r->odoo_id}"] = (string) $r->name;
        }
        $out = [];
        foreach ($keys as $k) $out[$k] = $found[$k] ?? "{$what} رقم " . substr($k, strpos($k, ':') + 1) . ' (لم يُستورد اسمُه)';

        return $out;
    }
}
