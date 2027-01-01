<?php

namespace Tests\Feature\Partials;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Insights\Strategy\Flow\OrderFlows;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** من الأمر إلى القبض ومن الشراء إلى السداد (E-051): بالرابط الذي كتبه أودو وحدَه، وما لا رابطَ له يُعدّ ولا يُخمَّن */
class OrderFlowsTest extends TestCase
{
    use \Tests\Feature\Mobile\InteractsWithMobileAuth;
    use MirrorFixture;

    private const THROUGH = '2026-06-21 06:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-06-21 12:00:00');
        $this->open($this->src);
    }

    private function open(OdooCompany $s): void
    {
        $this->synced($s, self::THROUGH);
        $this->booksOn($s->company, $s, self::THROUGH);
        $this->supplied($s, self::THROUGH);
        DB::table('odoo_sync_cursors')->where('connection_id', $s->connection_id)->where('entity', 'invoice_lines')->update(['transform_version' => 2, 'complete_version' => 2]);
        $this->account(12, '1200', 'عملاء', 'asset_receivable', $s);
        $this->account(21, '2100', 'مورّدون', 'liability_payable', $s);
        $this->account(1, '1000', 'بنك', 'asset_cash', $s);
        CompanyFeatures::set($this->owner, SectionAccess::VALUE, $s->company_id, true, 'تجربة');
    }

    /** أمرٌ وفاتورتُه وسدادُها. و`$link` ما كتبه أودو على البند، وnull = رقمُ سطر الأمر نفسِه */
    private function sold(string $day, ?string $billed, ?string $paid, ?string $link = null, string $amount = '10', ?OdooCompany $s = null): void
    {
        $s ??= $this->src;
        $order = $this->order($day, [[40, $amount]], ['amount_untaxed' => $amount], $s);
        $line = DB::table('odoo_sales_order_lines')->where('order_id', $order)->value('odoo_id');
        if ($billed === null) return;
        $link ??= (string) $line;
        $inv = $this->invoice($billed, $amount, [[40, $amount, ['sale_line_odoo_ids' => $link, 'sale_line_odoo_id' => ctype_digit($link) ? (int) $link : null]]], [], $s);
        $move = (int) DB::table('odoo_invoices')->where('id', $inv)->value('odoo_id');
        $l = $this->entry($billed, [[12, $amount, '0']], ['move_odoo_id' => $move, 'move_type' => 'out_invoice'], $s);
        if ($paid !== null) $this->reconcile($l[0], $this->entry($paid, [[1, $amount, '0'], [12, '0', $amount]], [], $s)[1], $amount, $paid, [], $s);
    }

    private function bought(string $day, string $billed, ?string $paid, bool $linked = true): void
    {
        $order = $this->purchase($day, null, [[40, '1', '1']]);
        $line = (int) DB::table('odoo_purchase_order_lines')->where('purchase_id', $order)->value('odoo_id');
        $l = $this->entry($billed, [[50, '8', '0', ['purchase_line_odoo_id' => $linked ? $line : null]], [21, '0', '8']], ['move_type' => 'in_invoice']);
        if ($paid !== null) $this->reconcile($this->entry($paid, [[21, '8', '0'], [1, '0', '8']])[0], $l[1], '8', $paid);
    }

    private function who(array $matrix = [], ?string $company = null): User
    {
        return $this->reader([$company ?? $this->co->id], $matrix + self::booksMatrix() + ['okrs' => ['v' => 1], 'tickets' => ['v' => 1]], ['flags' => ['reports' => 1]]);
    }

    private function ways(?User $u = null, ?string $company = null): array
    {
        Cache::flush();

        return array_column(OrderFlows::of($u ?? $this->who(['purchases' => ['v' => 1]]), $company ?? $this->co->id), null, 'key');
    }

    public function test_الأيامُ_بين_الخطوات_وما_لا_رابطَ_له_يُعدّ_ولا_يُخمَّن(): void
    {
        foreach (range(1, 10) as $n) $this->sold('2026-03-01', $n <= 6 ? '2026-03-04' : '2026-03-09', $n <= 6 ? '2026-03-14' : '2026-04-08');
        $this->sold('2026-06-01', null, null);
        $this->sold('2026-05-01', '2026-05-02', null, '');              // بالمبلغ نفسِه والعميلِ نفسِه، ولم يربطها أودو
        $this->sold('2026-05-01', '2026-05-02', null, '999999');        // أمرُها ليس عندنا
        foreach (range(1, 10) as $n) $this->bought('2026-02-01', '2026-02-11', $n <= 9 ? '2026-03-03' : null);
        $this->bought('2026-02-01', '2026-02-11', null, false);

        $w = $this->ways();
        $this->assertSame(['ok', 13, 10, 12, 11, 1, 1], [$w['sale']['state'], $w['sale']['orders'], $w['sale']['billed'], $w['sale']['documents'], $w['sale']['linked'], $w['sale']['unlinked'], $w['sale']['stray']]);
        $this->assertSame([[10, 3, 8, null], [10, 0, 10, 30]], array_map(fn ($s) => [$s['done'], $s['waiting'], $s['half'], $s['most']], $w['sale']['steps']));
        $this->assertSame(['ok', 11, 10, 11, 1], [$w['buy']['state'], $w['buy']['orders'], $w['buy']['billed'], $w['buy']['documents'], $w['buy']['unlinked']]);
        $this->assertSame([10, 1, 10], [$w['buy']['steps'][0]['done'], $w['buy']['steps'][0]['waiting'], $w['buy']['steps'][0]['half']]);
        $this->assertSame([9, 1, null], [$w['buy']['steps'][1]['done'], $w['buy']['steps'][1]['waiting'], $w['buy']['steps'][1]['half']], 'أقلُّ من عشرٍ لا تُقال لها مدة');

        $u = $this->who(['purchases' => ['v' => 1]]);
        $this->actingAs($u)->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->assertSee('من أمر البيع إلى القبض')->assertSee('من أمر الشراء إلى السداد')->assertSee('لا أمرَ وراءها في أودو');
    }

    public function test_فاتورةٌ_لأمرين_وأمرٌ_بفاتورتين_وإشعارٌ_يُغلقها(): void
    {
        $this->sold('2026-03-01', null, null);
        $this->sold('2026-03-05', null, null);
        [$a, $b] = DB::table('odoo_sales_order_lines')->orderBy('odoo_id')->pluck('odoo_id')->map('intval')->all();
        $inv = fn (string $day, string $ids) => $this->invoice($day, '10', [[40, '10', ['sale_line_odoo_ids' => $ids, 'sale_line_odoo_id' => ctype_digit($ids) ? (int) $ids : null]]]);
        $move = (int) DB::table('odoo_invoices')->where('id', $inv('2026-03-10', "{$a},{$b}"))->value('odoo_id');
        $inv('2026-03-20', (string) $a);
        $l = $this->entry('2026-03-10', [[12, '10', '0']], ['move_odoo_id' => $move, 'move_type' => 'out_invoice']);
        $this->reconcile($l[0], $this->entry('2026-03-12', [[12, '0', '10']], ['move_type' => 'out_refund'])[0], '10', '2026-03-12');
        $s = $this->ways()['sale'];
        $this->assertSame([2, 2, 2, 2, 0], [$s['orders'], $s['billed'], $s['documents'], $s['linked'], $s['stray']]);
        $this->assertSame([0, 0], [$s['steps'][1]['done'], $s['steps'][1]['waiting']]);
        $this->assertStringContainsString('بإشعارٍ دائن', implode(' ', $s['notes']));
    }

    public function test_وما_لا_يقوله_الخادمُ_أو_لم_يُقرأ_بعد_يُقال_سببُه(): void
    {
        $this->sold('2026-03-01', '2026-03-04', null);
        $cur = fn (string $e, array $x) => DB::table('odoo_sync_cursors')->where('entity', $e)->update($x);
        $cur('invoice_lines', ['lacks' => 'sale_line_ids']);
        $cur('ledger@1', ['lacks' => 'purchase_line_id']);
        $w = $this->ways();
        $this->assertSame(['unavailable', 'unavailable', [], 0], [$w['sale']['state'], $w['buy']['state'], $w['sale']['steps'], $w['sale']['unlinked']]);
        $this->assertStringContainsString('تطبيقُ المبيعات غيرُ مثبّت', $w['sale']['reason']);
        $this->assertStringContainsString('تطبيقُ المشتريات غيرُ مثبّت', $w['buy']['reason']);
        $cur('invoice_lines', ['lacks' => null, 'complete_version' => 1]);
        $this->assertStringContainsString('ولم يكتمل بعد', $this->ways()['sale']['reason']);
        $this->absent(['purchases']);
        $this->assertStringContainsString('غيرُ مثبّتٍ في أودو', $this->ways()['buy']['reason']);
        $this->actingAs($this->who())->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->assertSee('غير متاح: يُعاد استيرادُ الفواتير');
    }

    /** شركتان في حسابين بأرقامٍ متطابقة: لا أمرَ من إحداهما يُنسب إلى فاتورة الأخرى، ولا يُقرأ ما ليس للقارئ */
    public function test_لا_تختلط_شركتان_ولا_يراها_من_لا_يقرأ_الدفاتر(): void
    {
        $b = $this->company('شركة باء');
        $s = $this->source($b, 'KWD');
        $this->open($s);
        $this->sold('2026-03-01', '2026-03-04', null);
        $line = (string) DB::table('odoo_sales_order_lines')->value('odoo_id');
        $this->sold('2026-03-01', '2026-03-04', null, $line, '10', $s);   // رقمُ سطرٍ في الحساب الآخر
        $w = $this->ways($this->who([], $b->id), $b->id);
        $this->assertSame(['sale'], array_keys($w), 'من لا يقرأ المشتريات لا يعرف أن هناك طريقاً');
        $this->assertSame([1, 0, 1], [$w['sale']['orders'], $w['sale']['billed'], $w['sale']['stray']]);
        $this->assertSame([], $this->ways($this->who([], $b->id)));
        $this->assertSame([], $this->ways($this->reader([$this->co->id], ['fin' => ['v' => 1]])));
        $this->assertSame([], $this->ways($this->reader([$this->co->id], self::booksMatrix(), ['field_rules' => ['fin' => ['total' => 'hide']]])));
        $this->assertSame([], $this->ways($this->reader([$this->co->id], self::booksMatrix(), ['scope' => 'proj'])));
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], $this->co->id, false, 'تجربة');
        $this->assertSame([], $this->ways());
    }

    public function test_وعلى_الجوال_الجوابُ_نفسُه(): void
    {
        $this->sold('2026-03-01', '2026-03-04', null);
        $u = $this->who(['purchases' => ['v' => 1]]);
        $got = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/strategy/processes?company=' . $this->co->id)->assertOk()->json('data.orders');
        $this->assertSame(OrderFlows::of($u, $this->co->id), $got);
    }
}
