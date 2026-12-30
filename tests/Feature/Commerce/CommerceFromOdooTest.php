<?php

namespace Tests\Feature\Commerce;

use App\Models\Company;
use App\Models\OdooConnection;
use App\Models\Setting;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\Subscriptions;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** من خادم أودو (في الذاكرة) إلى الرقم: ما يكتبه الاستيرادُ الحقيقيّ هو ما يقرؤه الحساب، لا ما تصنعه الاختبارات */
class CommerceFromOdooTest extends TestCase
{
    use FakesOdooServer;

    private const H = 'a.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
    }

    public function test_المستوردُ_يصل_إلى_الكميّات_والاشتراكات(): void
    {
        $a = $this->odooHost(self::H);
        $this->odooOrder(self::H, 1, '2025-10-01 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9', ['product_uom_qty' => 9.0]);
        $this->odooOrder(self::H, 2, '2026-02-10 10:00:00', '90', ['is_subscription' => true, 'subscription_state' => '3_progress', 'recurring_monthly' => 7.5, 'start_date' => '2026-02-15', 'end_date' => '2026-03-20', 'next_invoice_date' => '2026-03-15']);
        $this->odooLine(self::H, 20, 2, '90', ['product_uom_qty' => 90.0]);
        $this->odooQuant(self::H, 1, 40, '12', ['reserved_quantity' => 2.0]);
        $this->odooPurchase(self::H, 5, '2026-03-01 08:00:00', '10');
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);

        $b = StockBook::forCompany($hub->id);
        $this->assertSame(['ok', 'ok', 'ok', true], [$b->stock->state, $b->sales->state, $b->purchases->state, $b->isWhole()]);
        $r = array_values($b->rows());
        $this->assertCount(1, $r);
        $this->assertSame(['12', '2', '10', '1', 10], [$r[0]['on_hand'], $r[0]['reserved'], $r[0]['free'], $r[0]['rate'], $r[0]['cover']]);
        $s = Subscriptions::forReader($this->owner, $hub->id)->summary();
        $this->assertSame(['ok', '7.500', 1, 1, 1], [$s['state'], $s['monthly'], $s['counts']['active'], $s['counts']['renewing'], $s['counts']['started']]);
    }

    public function test_قاعدةٌ_بلا_مخزونٍ_ولا_اشتراكاتٍ_تقول_ذلك(): void
    {
        $a = $this->odooHost(self::H);
        $this->odooOrder(self::H, 1, '2026-02-10 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9');
        foreach (['stock.quant', 'purchase.order', 'purchase.order.line'] as $m) unset($this->odoo[self::H][$m]);
        $this->odooLacks[self::H . '|sale.order'] = ['is_subscription', 'subscription_state', 'recurring_monthly', 'start_date', 'end_date', 'next_invoice_date'];
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        MirrorSync::run($a, 30);

        $b = StockBook::forCompany($hub->id);
        $this->assertSame(['not_installed', 'not_installed', []], [$b->stock->state, $b->purchases->state, $b->rows()]);
        $this->assertStringContainsString('غيرُ مثبّتٍ في المصدر', (string) $b->stock->reason);
        $s = Subscriptions::forReader($this->owner, $hub->id)->summary();
        $this->assertSame(['none', null], [$s['state'], $s['monthly']]);
        $this->assertStringContainsString('غيرُ مثبّتٍ في المصدر', $s['reason']);
    }

    /** صنفٌ يُحسب بالحبّة ويُباع ويُشترى بالدزينة: ٩٠ دزينةً في ٩٠ يوماً = ١٢ حبّةً كلَّ يوم */
    private function dozens(array $units, string $saleField, string $buyField, array $product = ['uom_id' => [1, 'حبّة']]): Company
    {
        $this->odooExtra = ['sale.order.line' => [$saleField], 'purchase.order.line' => [$buyField], 'product.product' => ['uom_id']];
        $a = $this->odooHost(self::H);
        foreach ($units as $id => $u) $this->odooPut(self::H, 'uom.uom', $id, $u);
        $this->odooPut(self::H, 'product.product', 40, $product + ['name' => 'صنف أربعون', 'default_code' => 'P40', 'categ_id' => false, 'active' => true]);
        $this->odooOrder(self::H, 1, '2025-10-01 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9', [$saleField => [2, 'دزينة']]);
        $this->odooOrder(self::H, 2, '2026-02-10 10:00:00', '90');
        $this->odooLine(self::H, 20, 2, '90', ['product_uom_qty' => 90.0, $saleField => [2, 'دزينة']]);
        $this->odooQuant(self::H, 1, 40, '240');
        $this->odooPurchase(self::H, 5, '2026-03-01 08:00:00', '10', ['date_planned' => '2026-03-15 08:00:00']);
        $this->odoo[self::H]['purchase.order.line'][50] = [$buyField => [2, 'دزينة'], 'date_planned' => '2026-03-15 08:00:00'] + $this->odoo[self::H]['purchase.order.line'][50];
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);

        return $hub;
    }

    public function test_الدزينةُ_تُحوَّل_إلى_الحبّة_بمعامل_أودو_في_الإصدارين(): void
    {
        $want = ['حبّة', '240', '12', '1080', 20, '36', 'ok'];
        $of = fn (Company $hub) => (fn (array $r) => [$r['unit'], $r['free'], $r['rate'], $r['sold'], $r['cover'], $r['incoming'], $r['state']])(array_values(StockBook::forCompany($hub->id)->rows())[0]);
        // حتى ١٨: فئةٌ ومعاملٌ ومقلوبُه
        $old = $this->dozens([1 => ['name' => 'حبّة', 'category_id' => [1, 'عدد'], 'factor' => 1.0, 'factor_inv' => 1.0], 2 => ['name' => 'دزينة', 'category_id' => [1, 'عدد'], 'factor' => 0.0833333333, 'factor_inv' => 12.0]], 'product_uom', 'product_uom');
        $this->assertSame($want, $of($old));
        $key = array_key_first(StockBook::forCompany($old->id)->rows());
        $this->actingAs($this->owner)->get(route('companystock.item', ['company' => $old->id, 'item' => $key]))->assertOk()->assertSee('حبّة')->assertSee('دزينة');
    }

    public function test_شجرةُ_الوحدات_في_الإصدار_الجديد_ووحدةٌ_من_فئةٍ_أخرى(): void
    {
        $tree = [1 => ['name' => 'حبّة', 'relative_uom_id' => false, 'parent_path' => '1/', 'factor' => 1.0], 2 => ['name' => 'دزينة', 'relative_uom_id' => [1, 'حبّة'], 'parent_path' => '1/2/', 'factor' => 12.0],
            3 => ['name' => 'كيلو', 'relative_uom_id' => false, 'parent_path' => '3/', 'factor' => 1.0]];
        $this->odooLacks[self::H . '|uom.uom'] = ['category_id', 'factor_inv'];
        $hub = $this->dozens($tree, 'product_uom_id', 'product_uom_id');
        $r = array_values(StockBook::forCompany($hub->id)->rows())[0];
        $this->assertSame(['12', 20, '36'], [$r['rate'], $r['cover'], $r['incoming']]);

        // صار الصنفُ يُحسب بالكيلو، والبيعُ بالدزينة: لا معاملَ بين فئتين
        $this->odoo[self::H]['product.product'][40] = ['uom_id' => [3, 'كيلو'], 'write_date' => '2026-03-10 12:30:00'] + $this->odoo[self::H]['product.product'][40];
        $this->travel(65)->minutes();
        MirrorSync::run(OdooConnection::sole(), 30);
        $r = array_values(StockBook::forCompany($hub->id)->rows())[0];
        $this->assertSame(['unknown', '240', null, null, null, null, null, null], [$r['state'], $r['free'], $r['rate'], $r['cover'], $r['runs_out'], $r['sold'], $r['incoming'], $r['suggest']]);
        $this->assertStringContainsString('وحدةُ القياس', $r['why']);
        $key = array_key_first(StockBook::forCompany($hub->id)->rows());
        $this->actingAs($this->owner)->get(route('companystock.item', ['company' => $hub->id, 'item' => $key]))->assertOk()->assertSee('متى ينفد: غيرُ معلوم')->assertSee('ولا معاملَ بينهما')->assertDontSee('اطلب نحو');
    }

    public function test_نفادُ_المستودع_كلِّه_يُقبل_حين_يُرى_ما_خرج_منه_ويُرفض_حين_لا_يُرى_شيء(): void
    {
        $a = $this->odooHost(self::H);
        $this->odooOrder(self::H, 1, '2025-10-01 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9');
        for ($i = 1; $i <= 6; $i++) $this->odooQuant(self::H, $i, 40, '5', ['location_id' => [$i, 'رفّ ' . $i]]);
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        MirrorSync::run($a, 30);
        $book = fn () => StockBook::forCompany($hub->id);
        $this->assertSame(['30', true], [array_values($book()->rows())[0]['on_hand'], $book()->isWhole()]);

        // الردُّ فارغٌ من كلِّ مكان: قد تكون صلاحيةً ضاقت. الرصيدُ القديم يبقى بسببه، ولا يُحكم به
        $was = $this->odoo[self::H]['stock.quant'];
        $this->odoo[self::H]['stock.quant'] = [];
        $this->travel(21)->hours();
        MirrorSync::run($a, 30);
        $this->assertSame(['30', false], [array_values($book()->rows())[0]['on_hand'], $book()->isWhole()]);
        $this->assertStringContainsString('رُفضت مطابقةُ', implode(' ', $book()->stock->notes));
        $this->actingAs($this->owner)->get(route('companystock.index', ['company' => $hub->id, 'state' => 'all']))->assertOk()->assertSee('رُفضت مطابقةُ');

        // خرج كلُّه إلى العملاء: صفوفُه هناك تُرى، فالفراغُ حقّ
        foreach ($was as $id => $q) $this->odooQuant(self::H, 100 + $id, 40, '5', ['location_id' => [90, 'عملاء'], 'usage' => 'customer']);
        $this->travel(21)->hours();
        MirrorSync::run($a, 30);
        $this->assertSame([0, true, []], [DB::table('odoo_stock_levels')->whereNull('removed_at')->count(), $book()->isWhole(), $book()->stock->notes]);
    }

    public function test_مجموعُ_بنود_الأمر_يطابق_المصدر_بعد_كلِّ_تغيير(): void
    {
        $a = $this->odooHost(self::H);
        for ($o = 1; $o <= 6; $o++) $this->odooOrder(self::H, $o, "2026-02-0{$o} 10:00:00", '10');
        for ($o = 1; $o <= 4; $o++) foreach ([1, 2, 3] as $n) $this->odooLine(self::H, $o * 10 + $n, $o, "{$o}.{$n}5");
        $hub = $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $this->totalsMatch('أوّلُ استيراد');

        $this->odooLine(self::H, 11, 1, '99.5', [], '2026-03-10 12:30:00');                       // تعديل
        $this->odooLine(self::H, 51, 5, '7.125', [], '2026-03-10 12:30:00');                      // بندٌ لأمرٍ كان بلا بنود
        $this->odooLine(self::H, 22, 6, '2.25', [], '2026-03-10 12:30:00');                       // انتقل إلى أمرٍ آخر
        $this->travel(65)->minutes();
        MirrorSync::run($a, 30);
        $this->totalsMatch('تعديلٌ وإضافةٌ وانتقال');

        unset($this->odoo[self::H]['sale.order.line'][33]);
        $this->travel(21)->hours();
        MirrorSync::run($a, 30);
        $this->totalsMatch('حُذف بند');
        $this->assertSame(0, DB::table('odoo_sales_orders')->whereNull('lines_subtotal')->count());

        // والرقمُ واحدٌ من المجموع ومن البنود
        $total = fn () => \App\Support\Metrics\Commerce\CustomerBook::forCompany($hub->id)->segments()['total'];
        $fast = $total();
        DB::table('odoo_sales_orders')->update(['lines_subtotal' => null]);
        Cache::flush();
        $this->assertSame([$fast, true], [$total(), (float) $fast > 100]);
    }

    public function test_ما_فُتح_يُحسب_بعد_الاستيراد_لا_عند_فتحه_ثانيةً(): void
    {
        $a = $this->odooHost(self::H);
        $this->odooOrder(self::H, 1, '2025-10-01 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9', ['product_uom_qty' => 9.0]);
        $this->odooOrder(self::H, 2, '2026-02-10 10:00:00', '90');
        $this->odooLine(self::H, 20, 2, '90', ['product_uom_qty' => 90.0]);
        $this->odooQuant(self::H, 1, 40, '12');
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        MirrorSync::run($a, 30);
        $heavy = function (\Closure $do): int {
            $n = 0;
            DB::listen(function ($q) use (&$n) {
                if (preg_match('/count\(distinct|join .?odoo_sales_order_lines/i', $q->sql)) $n++;
            });
            $do();
            $was = $n;
            $n = PHP_INT_MIN;   // مستمعٌ قديمٌ لا يُزال

            return $was;
        };
        $this->assertSame(0, $heavy(fn () => $this->artisan('hub:odoo-sync')->assertSuccessful()), 'لم يفتحها أحد');
        $open = fn () => $this->actingAs($this->owner)->get(route('companystock.index', ['company' => $hub->id]))->assertOk() && $this->get(route('companycustomers.index', ['company' => $hub->id]))->assertOk();
        $this->assertGreaterThan(0, $heavy($open));

        $this->travel(16)->minutes();
        $this->odooLine(self::H, 21, 2, '50', ['product_uom_qty' => 90.0], '2026-03-10 12:10:00');
        $this->assertGreaterThan(0, $heavy(fn () => $this->artisan('hub:odoo-sync')->assertSuccessful()));
        $this->assertSame(0, $heavy($open), 'يُقرأ المحفوظُ بعد الاستيراد');
        $this->assertSame('2', array_values(StockBook::forCompany($hub->id)->rows())[0]['rate'], 'وفيه ما استُورد الآن');
    }

    private function totalsMatch(string $when): void
    {
        $want = array_fill_keys(array_keys($this->odoo[self::H]['sale.order']), 0.0);
        foreach ($this->odoo[self::H]['sale.order.line'] as $l) $want[$l['order_id'][0]] += $l['price_subtotal'];
        $got = DB::table('odoo_sales_orders')->orderBy('odoo_id')->pluck('lines_subtotal', 'odoo_id')->map(fn ($v) => number_format((float) $v, 4))->all();
        $this->assertSame(array_map(fn ($v) => number_format($v, 4), $want), $got, $when);
    }
}
