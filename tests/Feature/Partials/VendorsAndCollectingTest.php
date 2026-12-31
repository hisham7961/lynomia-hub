<?php

namespace Tests\Feature\Partials;

use App\Models\Role;
use App\Models\StockItem;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\VendorOrders;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** المورّدون كما في أودو بجانب مورّدي Hub (E-043)، وكم يمضي من الفاتورة إلى سدادها (E-051) */
class VendorsAndCollectingTest extends TestCase
{
    use MirrorFixture;

    private const BUYER = ['fin' => ['v' => 1], 'suppliers' => ['v' => 1], 'purchases' => ['v' => 1], 'stock' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-06-21 12:00:00');
    }

    private function buyer(array $companies, array $matrix = self::BUYER, array $rules = []): User
    {
        return $this->reader($companies, $matrix, ['flags' => ['reports' => 1, 'admin' => 1]] + ($rules ? ['field_rules' => $rules] : []));
    }

    private function buys(): void
    {
        $this->supplied(null, '2026-06-21 06:00:00');
        $this->customer(501, 'مصنع الشرق');
        $this->customer(502, 'فرع مصنع الشرق', 501);
        $this->customer(503, 'مورّد الغرب');
        $buy = fn (int $who, string $amount, string $day, ?string $planned, array $lines, array $x = []) => $this->purchase($day, $planned, $lines, $x + ['partner_odoo_id' => $who, 'amount_untaxed' => $amount]);
        $buy(501, '60', '2026-05-01', '2026-05-10', [[1, '10', '10']]);
        $buy(502, '20', '2026-05-02', '2026-05-12', [[1, '10', '4'], [2, '5', '1']]);      // فرعٌ يُحسب لأصله، والأمرُ المتأخّرُ واحدٌ ببنديه
        $buy(503, '20', '2026-06-01', '2026-06-30', [[1, '10', '0']]);                      // لم يحن
        $buy(503, '0', '2026-06-01', '2026-06-05', [[1, '10', null]]);                      // لم يقل المصدرُ ما وصل
        $buy(503, '500', '2026-06-02', '2026-06-05', [[1, '10', '0']], ['state' => 'cancel']);
    }

    public function test_المشتريات_بالمورد_وحصته_وما_تاخر(): void
    {
        $this->buys();
        $r = VendorOrders::read($this->buyer([$this->co->id]), $this->co->id);
        $this->assertSame(['ok', '100.000', 1, 2], [$r['state'], $r['total'], $r['late'], $r['vendors']]);
        $this->assertSame([['name' => 'مصنع الشرق', 'spend' => '80.000', 'late' => 1, 'oldest' => '2026-05-12', 'share' => '80.0'], ['name' => 'مورّد الغرب', 'spend' => '20.000', 'late' => 0, 'oldest' => null, 'share' => '20.0']], $r['rows']);
        $this->actingAs($this->owner)->get(route('supplierscores'))->assertOk()->assertSee('المورّدون في أودو')->assertSee('مصنع الشرق');
    }

    public function test_لا_يراها_من_شركة_اخرى_ولا_من_حُجب_عنه_حقل_منها(): void
    {
        $this->buys();
        $b = $this->company('شركة باء');
        $far = $this->buyer([$b->id]);
        $this->assertSame([], VendorOrders::companies($far));
        $this->assertSame([], VendorOrders::read($far, $this->co->id)['rows']);
        $this->assertSame([], VendorOrders::companies($this->buyer([$this->co->id], self::BUYER, ['purchases' => ['amount' => 'hide']])));
        $this->assertSame([], VendorOrders::companies($this->buyer([$this->co->id], self::BUYER, ['suppliers' => ['name' => 'hide']])));
        $this->assertSame([], VendorOrders::companies($this->buyer([$this->co->id], ['suppliers' => ['v' => 1], 'fin' => ['v' => 1]])));
        $this->actingAs($this->owner)->get(route('supplierscores', ['company' => $b->id]))->assertNotFound();
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['purchases']['feature'], $this->co->id, false, 'تجربة');
        $this->get(route('supplierscores'))->assertOk()->assertDontSee('المورّدون في أودو');
    }

    public function test_ما_لم_يُستورد_لا_يصير_صفرا(): void
    {
        $this->supplied(null, '2026-06-21 06:00:00');
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'purchases%')->update(['first_completed_at' => null]);
        $r = VendorOrders::read($this->buyer([$this->co->id]), $this->co->id);
        $this->assertNotSame('ok', $r['state']);
        $this->assertNull($r['total']);
        $this->actingAs($this->owner)->get(route('supplierscores'))->assertOk()->assertSee('غير متاح:');
    }

    /** رصيدٌ في Hub ورصيدٌ في أودو لصنفٍ واحد: لا يُجمعان، وكلُّ شاشةٍ تقول مصدرَها */
    public function test_رصيد_كل_صنف_من_مصدر_واحد_معروف(): void
    {
        $this->supplied(null, '2026-06-21 06:00:00');
        $this->synced($this->src, '2026-06-21 06:00:00');
        $this->item(1, 'عطر');
        $this->stock(1, '30');
        StockItem::create(['name' => 'عطر', 'qty' => 7, 'company_id' => $this->co->id]);
        $rows = StockBook::forReader($this->owner, $this->co->id)->rows();
        $this->assertSame(['30'], array_values(array_map(fn (array $r) => (string) \Brick\Math\BigDecimal::of($r['on_hand'])->strippedOfTrailingZeros(), $rows)));
        $this->actingAs($this->owner)->get(route('companystock.index', ['company' => $this->co->id]))->assertOk()->assertSee('أودو');
        $this->assertEquals(7, StockItem::query()->sole()->qty);
    }

    private function process(array $matrix): User
    {
        CompanyFeatures::set($this->owner, SectionAccess::VALUE, $this->co->id, true, 'تجربة');

        return $this->reader([$this->co->id], $matrix + ['okrs' => ['v' => 1], 'tickets' => ['v' => 1]]);
    }

    public function test_من_الفاتورة_الى_التحصيل(): void
    {
        $this->booksOn(null, null, '2026-06-21 06:00:00');
        $this->account(12, '1200', 'عملاء', 'asset_receivable');
        $this->account(1, '1000', 'بنك', 'asset_cash');
        $this->account(40, '4000', 'مبيعات', 'income');
        // عشرُ فواتيرَ سُدّدت بعد 10 أيامٍ أو 20، وواحدةٌ تنتظر
        foreach (range(1, 10) as $n) {
            $sale = $this->entry('2026-03-01', [[12, '10', '0'], [40, '0', '10']], ['move_type' => 'out_invoice']);
            $day = $n <= 6 ? '2026-03-11' : '2026-03-21';
            $paid = $this->entry($day, [[1, '10', '0'], [12, '0', '10']]);
            $this->reconcile($sale[0], $paid[1], '10', $day);
        }
        $this->entry('2026-06-10', [[12, '25', '0', ['due_day' => '2026-06-15']], [40, '0', '25']], ['move_type' => 'out_invoice']);

        $u = $this->process(self::booksMatrix());
        $r = $this->actingAs($u)->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->assertSee('من الفاتورة إلى التحصيل');
        $c = $r->viewData('collecting');
        $this->assertSame(['ok', 10, 10, 20, '25.000', '25.000'], [$c['state'], $c['settled'], $c['half'], $c['most'], $c['open'], $c['overdue']]);

        // من لا يقرأ الدفاتر لا يعرف أن هناك قسماً
        $this->actingAs($this->process(['fin' => ['v' => 1]]))->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->assertDontSee('من الفاتورة إلى التحصيل');
    }

    public function test_اقل_من_عشر_فواتير_لا_تُقال_لها_مدة(): void
    {
        $this->booksOn(null, null, '2026-06-21 06:00:00');
        $this->account(12, '1200', 'عملاء', 'asset_receivable');
        $this->account(40, '4000', 'مبيعات', 'income');
        $this->entry('2026-06-10', [[12, '25', '0'], [40, '0', '25']], ['move_type' => 'out_invoice']);
        $this->actingAs($this->process(self::booksMatrix()))->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->assertSee('لا تُعرف المدة بعد');
    }
}
