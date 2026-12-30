<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooInvoice;
use App\Models\Mirror\OdooInvoiceLine;
use App\Models\Mirror\OdooPartner;
use App\Models\Mirror\OdooProduct;
use App\Models\Mirror\OdooSalesOrder;
use App\Models\Mirror\OdooSalesOrderLine;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Models\Mirror\OdooSyncRun;
use App\Support\Ops\Health;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorFreshness;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\MethodAllowlist;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** استيرادُ أودو إلى المرآة: حسابان، شركتان، انقطاعٌ وإعادة، بندٌ متأخّر، حذف، ورفض */
class OdooMirrorSyncTest extends TestCase
{
    use FakesOdooServer;

    private const A = 'a.example.com';
    private const B = 'b.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
    }

    private function fresh(Company $c, string $group = 'orders'): array
    {
        return MirrorFreshness::for(MirrorScope::forCompany($c->id), $group);
    }

    public function test_two_accounts_with_the_same_ids_and_two_companies_stay_apart(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['ألف الثانية', 'USD']]);
        $b = $this->odooHost(self::B, [1 => ['باء', 'KWD']]);
        $this->odooOrder(self::A, 100, '2026-03-01 10:00:00', '10.125');
        $this->odooLine(self::A, 200, 100, '10.125');
        $this->odooOrder(self::A, 101, '2026-03-01 10:00:00', '7', ['company_id' => [2, 'x'], 'currency_id' => [2, 'USD']]);
        $this->odooOrder(self::B, 100, '2026-03-02 10:00:00', '99');
        $this->odooLine(self::B, 200, 100, '99');
        $hubA = $this->openOdoo($a);
        $hubB = $this->openOdoo($b);

        $this->assertSame('done', MirrorSync::run($a, 30)['status']);
        $this->assertSame('done', MirrorSync::run($b, 30)['status']);

        $this->assertSame(3, OdooSalesOrder::count());
        $this->assertSame(2, OdooSalesOrder::where('odoo_id', 100)->count(), 'المعرّفُ نفسُه في حسابين صفّان');
        $sum = fn (Company $c) => OdooSalesOrder::whereIn('odoo_company_id', MirrorScope::forCompany($c->id)->pluck('id'))->pluck('amount_untaxed')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([10.125], $sum($hubA), 'شركةُ أودو غيرُ المربوطة دخلت الرقم');
        $this->assertSame([99.0], $sum($hubB));
        $line = OdooSalesOrderLine::where('connection_id', $b->id)->sole();
        $this->assertSame(OdooSalesOrder::where('connection_id', $b->id)->sole()->id, $line->order_id, 'بندُ حسابٍ التصق بأمر حسابٍ آخر');
        // والشركاتُ تُرسل في كلِّ قراءةٍ للأرقام
        foreach ($this->odooCalls as $c) {
            if (str_starts_with($c['model'], 'res.') || $c['method'] === 'fields_get') continue;
            $this->assertSame($c['host'] === self::A ? [1, 2] : [1], $c['kw']['context']['allowed_company_ids'], $c['model']);
        }
    }

    public function test_running_the_same_batch_again_leaves_one_row_per_fact(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 100, '2026-03-01 10:00:00', '10');
        $this->odooLine(self::A, 200, 100, '10');
        $this->odooInvoice(self::A, 300, 'out_invoice', '2026-03-02', '10');
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $id = OdooSalesOrder::sole()->id;
        $this->odooOrder(self::A, 100, '2026-03-01 10:00:00', '12', [], '2026-03-10 09:05:00');
        $this->travel(20)->minutes();
        MirrorSync::run($a, 30);
        MirrorSync::run($a, 30);

        $o = OdooSalesOrder::sole();
        $this->assertSame($id, $o->id, 'الهويةُ المحلية تبدّلت فانقطعت البنود');
        $this->assertSame(12.0, (float) $o->amount_untaxed);
        foreach ([OdooSalesOrderLine::class, OdooInvoice::class, OdooInvoiceLine::class, OdooPartner::class, OdooProduct::class] as $m) $this->assertSame(1, $m::count(), $m);
    }

    public function test_an_interruption_mid_page_resumes_without_loss_or_duplicates(): void
    {
        $a = $this->odooHost(self::A);
        $n = MirrorSync::PAGE * 2 + 5;
        for ($i = 1; $i <= $n; $i++) $this->odooOrder(self::A, $i, '2026-03-01 10:00:00', '1');
        $hub = $this->openOdoo($a);

        // يموت بعد كتابة صفوف الصفحة الثانية وقبل حفظ مؤشّرها
        $boom = true;
        OdooSyncCursor::saving(function (OdooSyncCursor $c) use (&$boom) {
            if ($boom && $c->entity === 'orders' && (int) $c->cursor_odoo_id === MirrorSync::PAGE * 2) throw new \Error('انقطاع');
        });
        MirrorSync::run($a, 60, 'orders');
        $this->assertSame(MirrorSync::PAGE, OdooSalesOrder::count(), 'نصفُ صفحةٍ بقي بلا مؤشّر');
        $this->assertSame('never', $this->fresh($hub)['state']);

        $boom = false;
        $this->odooCalls = [];
        MirrorSync::run($a, 60, 'orders');
        $this->assertSame($n, OdooSalesOrder::count());
        $first = collect($this->odooCalls)->first(fn ($c) => $c['model'] === 'sale.order' && $c['method'] === 'search_read');
        $this->assertSame(['id', '>', MirrorSync::PAGE], $first['args'][0][0], 'بدأ من أوّل القراءة لا من موضعه');
        OdooSyncCursor::flushEventListeners();
        OdooSyncCursor::clearBootedModels();
    }

    public function test_time_runs_out_and_the_next_run_continues(): void
    {
        $a = $this->odooHost(self::A);
        for ($i = 1; $i <= MirrorSync::PAGE + 5; $i++) $this->odooOrder(self::A, $i, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        $this->odooBefore = fn (array $c) => $c['model'] === 'sale.order' && $c['method'] === 'search_read' ? usleep(1_050_000) : null;
        $r = MirrorSync::run($a, 1);
        $this->assertSame('partial', $r['status']);
        $this->assertSame(MirrorSync::PAGE, OdooSalesOrder::count());
        $this->odooBefore = null;
        $this->assertSame('done', MirrorSync::run($a, 60)['status']);
        $this->assertSame(MirrorSync::PAGE + 5, OdooSalesOrder::count());
    }

    public function test_a_record_edited_while_paging_is_not_lost(): void
    {
        $a = $this->odooHost(self::A);
        for ($i = 1; $i <= MirrorSync::PAGE + 5; $i++) $this->odooOrder(self::A, $i, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        $done = false;
        $this->odooBefore = function (array $c) use (&$done) {
            if ($done || $c['model'] !== 'sale.order' || ($c['args'][0][0][2] ?? 0) !== MirrorSync::PAGE) return;
            $done = true;   // بين الصفحتين: عُدّل أمرٌ قُرئ، وأمرٌ لم يُقرأ
            $this->odooOrder(self::A, 3, '2026-03-01 10:00:00', '50', [], '2026-03-10 09:00:30');
            $this->odooOrder(self::A, MirrorSync::PAGE + 2, '2026-03-01 10:00:00', '60', [], '2026-03-10 09:00:30');
        };
        MirrorSync::run($a, 60, 'orders');
        $this->assertSame(MirrorSync::PAGE + 5, OdooSalesOrder::count());
        $this->travel(15)->minutes();
        MirrorSync::run($a, 60, 'orders');
        $this->assertSame(50.0, (float) OdooSalesOrder::where('odoo_id', 3)->value('amount_untaxed'));
        $this->assertSame(60.0, (float) OdooSalesOrder::where('odoo_id', MirrorSync::PAGE + 2)->value('amount_untaxed'));
    }

    public function test_the_window_is_utc_whatever_the_app_timezone_is(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        MirrorSync::run($a, 30, 'orders');                       // ١٢:٠٠ الكويت = ٠٩:٠٠ عالمي
        $this->odooCalls = [];
        $this->travel(30)->minutes();
        // عُدّل بعد دقيقةٍ من القراءة الأولى بتوقيتٍ عالميّ: نافذةٌ بتوقيت الكويت كانت تُفلته ثلاثَ ساعات
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '2', [], '2026-03-10 09:01:00');
        MirrorSync::run($a, 30, 'orders');
        $this->assertSame(2.0, (float) OdooSalesOrder::sole()->amount_untaxed);
        $call = collect($this->odooCalls)->first(fn ($c) => $c['model'] === 'sale.order' && $c['method'] === 'search_read');
        $this->assertContains(['write_date', '>=', '2026-03-10 08:50:00'], $call['args'][0]);
    }

    public function test_the_business_day_is_the_offices_day(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-02-28 22:30:00', '1');
        $this->odooOrder(self::A, 2, '2026-02-28 20:59:59', '1');
        $hub = $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $this->assertSame(['2026-03-01', '2026-02-28'], OdooSalesOrder::orderBy('odoo_id')->pluck('order_day')->map(fn ($d) => substr($d, 0, 10))->all());
        $this->assertSame('2026-02-28 22:30:00', OdooSalesOrder::where('odoo_id', 1)->value('ordered_at_utc'));
        $f = $this->fresh($hub);
        $this->assertSame(['ok', '2026-02-28', '2026-03-10 12:00'], [$f['state'], $f['since_day'], $f['complete_through']->format('Y-m-d H:i')]);
    }

    public function test_a_late_line_brings_its_order_and_an_orphan_is_held_not_skipped(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $hub = $this->openOdoo($a);
        MirrorSync::run($a, 30);

        // وصل البندُ وأمرُه بعد أن مرّت خطوةُ الأوامر
        $this->travel(20)->minutes();
        $this->odooBefore = function (array $c) {
            if ($c['model'] !== 'sale.order.line' || isset($this->odoo[self::A]['sale.order'][2])) return;
            $this->odooOrder(self::A, 2, '2026-03-02 10:00:00', '5', [], '2026-03-10 09:20:00');
            $this->odooLine(self::A, 20, 2, '5', [], '2026-03-10 09:20:00');
            // وبندٌ لا يعيد أودو أمرَه (محجوبٌ لحظتَها) بوقتِ كتابةٍ قديم
            $this->odooLine(self::A, 21, 3, '7', [], '2026-03-10 09:00:00');
        };
        MirrorSync::run($a, 30);
        $this->odooBefore = null;
        $this->assertSame(OdooSalesOrder::where('odoo_id', 2)->value('id'), OdooSalesOrderLine::where('odoo_id', 20)->value('order_id'));
        $this->assertSame(['order_lines', 21, 'no_parent'], [($r = OdooSyncReject::sole())->entity, (int) $r->odoo_id, $r->code]);
        $this->assertSame(1, $this->fresh($hub)['held'], 'الرقمُ ناقصٌ ولا يُقال');

        // خارج نافذة التعديل وقبل موعد التطابق الدوريّ: لا يلحق البندُ بأمره إلا بإعادة المُمسَك (عيبُ Premier P3)
        $this->travel(2)->hours();
        $this->odooOrder(self::A, 3, '2026-03-02 10:00:00', '7', [], '2026-03-09 00:00:00');
        MirrorSync::run($a, 30, 'order_lines');
        $this->assertSame(1, OdooSalesOrderLine::where('odoo_id', 21)->count());
        $this->assertSame(0, OdooSyncReject::count());
    }

    public function test_a_bad_row_is_held_and_the_page_survives(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->odooOrder(self::A, 2, '2026-03-01 10:00:00', '1', ['currency_id' => false]);
        $this->odooOrder(self::A, 3, '2026-03-01 10:00:00', '1', ['amount_untaxed' => false]);
        $this->odooOrder(self::A, 4, '2026-03-01 10:00:00', '1', ['date_order' => false]);
        $this->odooOrder(self::A, 5, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        $this->assertSame('done', MirrorSync::run($a, 30, 'orders')['status']);
        $this->assertSame([1, 5], OdooSalesOrder::orderBy('odoo_id')->pluck('odoo_id')->map('intval')->all());
        $this->assertSame(['no_currency', 'bad_amount', 'no_date'], OdooSyncReject::orderBy('odoo_id')->pluck('code')->all());
        $this->assertSame(3, (int) OdooSyncRun::where('entity', 'orders')->value('skipped_count'));
    }

    public function test_a_refusal_is_a_failure_for_its_entity_and_never_zero(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->odooDeny[self::A . '|account.move'] = "You are not allowed to access 'Journal Entry' (account.move) records.\nContact ali@example.test";
        $hub = $this->openOdoo($a);
        $r = MirrorSync::run($a, 30);
        $this->assertSame('failed', $r['status']);
        $this->assertSame('ok', $this->fresh($hub)['state'], 'رفضُ الفواتير أوقف الأوامر');
        $f = $this->fresh($hub, 'invoices');
        $this->assertSame(['never', null], [$f['state'], $f['since_day']], 'الرفضُ صار «لا فواتير»');
        $c = OdooSyncCursor::where('entity', 'invoices')->sole();
        $this->assertGreaterThan(0, $c->failures);
        $this->assertStringContainsString('أودو رفض', $c->last_error);
        $this->assertStringNotContainsString('example.test', $c->last_error . OdooSyncRun::pluck('error')->implode(''));

        // وبعد استيرادٍ مكتمل، الرفضُ الجديد لا يمحو ولا يصفّر
        unset($this->odooDeny[self::A . '|account.move']);
        $this->odooInvoice(self::A, 9, 'out_invoice', '2026-03-01', '4');
        MirrorSync::run($a, 30);
        $this->odooDeny[self::A . '|account.move'] = 'Access Denied';
        $this->travel(2)->days();
        MirrorSync::run($a, 30);
        $this->assertSame(1, OdooInvoice::whereNull('removed_at')->count());
        $this->assertSame('stale', $this->fresh($hub, 'invoices')['state']);
    }

    public function test_deleted_records_are_marked_and_come_back_and_a_mass_disappearance_is_refused(): void
    {
        $a = $this->odooHost(self::A);
        for ($i = 1; $i <= 120; $i++) $this->odooOrder(self::A, $i, '2026-03-01 10:00:00', '1');
        $this->odooLine(self::A, 20, 1, '1');
        $this->odooLine(self::A, 21, 1, '2');
        $this->openOdoo($a);
        MirrorSync::run($a, 60);
        $keep = $this->odoo[self::A]['sale.order.line'][21];
        unset($this->odoo[self::A]['sale.order.line'][21]);
        $this->travel(21)->hours();
        MirrorSync::run($a, 60);
        $this->assertNotNull(OdooSalesOrderLine::where('odoo_id', 21)->value('removed_at'));
        $this->assertNull(OdooSalesOrderLine::where('odoo_id', 20)->value('removed_at'));
        $this->assertSame(1, (int) OdooSyncCursor::where('entity', 'order_lines')->value('source_count'));

        $this->odoo[self::A]['sale.order.line'][21] = $keep;   // عاد بوقت كتابته القديم
        $all = $this->odoo[self::A]['sale.order'];
        $this->odoo[self::A]['sale.order'] = array_slice($all, 0, 10, true);
        $this->travel(21)->hours();
        $r = MirrorSync::run($a, 60);
        $this->assertNull(OdooSalesOrderLine::where('odoo_id', 21)->value('removed_at'));
        $this->assertSame('failed', $r['entities']['orders#ids']['status']);
        $this->assertSame(120, OdooSalesOrder::whereNull('removed_at')->count(), 'صلاحيةٌ ضُيّقت بدت حذفاً');

        MirrorSync::run($a, 60, 'orders', allowRemoval: true);
        $this->assertSame(10, OdooSalesOrder::whereNull('removed_at')->count());
    }

    public function test_only_customer_name_and_country_and_no_free_text_are_stored(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->odooLine(self::A, 20, 1, '1');
        $this->odooPut(self::A, 'res.partner', 6, ['name' => 'موظفٌ لا بيعَ له', 'country_id' => false]);
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $p = OdooPartner::sole();
        $this->assertSame(['عميل خمسة', 'KW'], [$p->name, $p->country_code]);
        $dump = '';
        foreach (['odoo_partners', 'odoo_sales_orders', 'odoo_sales_order_lines', 'odoo_products', 'odoo_sync_runs', 'odoo_sync_cursors'] as $t) $dump .= DB::table($t)->get()->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['someone@example.test', '55555555', 'ملاحظةٌ خاصّة', 'وصفٌ حرّ', 'موظفٌ لا بيعَ له'] as $x) $this->assertStringNotContainsString($x, $dump);
        foreach ($this->odooCalls as $c) $this->assertSame([], array_intersect($c['kw']['fields'] ?? [], ['email', 'phone', 'note', 'street', 'vat']));

        // ومن ورد لاحقاً يُجلب، ومن تبدّل اسمُه يُتابَع
        $this->travel(20)->minutes();
        $this->odoo[self::A]['res.partner'][5]['name'] = 'اسمٌ جديد';
        $this->odoo[self::A]['res.partner'][5]['write_date'] = '2026-03-10 09:10:00';
        $this->odooOrder(self::A, 2, '2026-03-01 10:00:00', '1', ['partner_id' => [6, 'x']], '2026-03-10 09:10:00');
        MirrorSync::run($a, 30);
        $this->assertSame(['اسمٌ جديد', 'موظفٌ لا بيعَ له'], OdooPartner::orderBy('odoo_id')->pluck('name')->all());
    }

    public function test_every_call_the_import_makes_is_a_read_and_optional_fields_are_asked_only_where_they_exist(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooLacks[self::A . '|sale.order'] = ['website_id', 'currency_rate'];
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);
        $this->assertNotEmpty($this->odooCalls);
        foreach ($this->odooCalls as $c) $this->assertContains($c['method'], MethodAllowlist::READ_ONLY);

        // حقلٌ مطلوبٌ غائب: يُسمّى، ولا يُستورد الكيانُ ناقصاً
        $b = $this->odooHost(self::B);
        $this->odooLacks[self::B . '|sale.order'] = ['amount_untaxed'];
        $this->openOdoo($b);
        $this->assertStringContainsString('amount_untaxed', (string) MirrorSync::run($b, 30)['entities']['orders']['error']);
    }

    public function test_refunds_receipts_rates_and_supplier_bills(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooInvoice(self::A, 1, 'out_invoice', '2026-03-01', '10', ['currency_id' => [2, 'USD'], 'amount_total_signed' => 3.0]);
        $this->odooInvoice(self::A, 2, 'out_refund', '2026-03-02', '4', ['reversed_entry_id' => [1, 'x'], 'currency_id' => [2, 'USD']]);
        $this->odooInvoice(self::A, 3, 'in_invoice', '2026-03-02', '800');
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '8', ['currency_id' => [2, 'USD'], 'currency_rate' => 3.25]);
        $this->odooOrder(self::A, 2, '2026-03-01 10:00:00', '8', ['currency_id' => [2, 'USD']]);
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $this->assertSame([1, 2], OdooInvoice::orderBy('odoo_id')->pluck('odoo_id')->map('intval')->all(), 'فاتورةُ مورّدٍ دخلت');
        $this->assertSame([10, 20], OdooInvoiceLine::orderBy('odoo_id')->pluck('odoo_id')->map('intval')->all(), 'سطورُ القيد ليست بنوداً');
        $this->assertSame(1, (int) OdooInvoice::where('odoo_id', 2)->value('reversed_odoo_id'));
        $this->assertEqualsWithDelta(0.3, (float) OdooInvoice::where('odoo_id', 1)->value('rate_to_company'), 1e-9);
        $this->assertNull(OdooInvoice::where('odoo_id', 2)->value('rate_to_company'), 'سعرٌ مجهولٌ افتُرض');
        $this->assertEqualsWithDelta(1 / 3.25, (float) OdooSalesOrder::where('odoo_id', 1)->value('rate_to_company'), 1e-9);
        $this->assertNull(OdooSalesOrder::where('odoo_id', 2)->value('rate_to_company'));
    }

    public function test_nothing_happens_until_a_company_is_enabled_and_one_run_at_a_time(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        MirrorSync::discover($a);
        $this->odooCalls = [];
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame([], $this->odooCalls, 'نودي أودو بلا شركةٍ مفعَّلة');
        $this->assertSame('ok', setting('heartbeat.odoo-sync.meta')['result']);
        $this->assertArrayHasKey('odoo-sync', Health::JOBS);

        $hub = $this->openOdoo($a);
        $lock = Cache::lock('odoo-sync:' . $a->id, 60);
        $lock->get();
        $this->assertSame('busy', MirrorSync::run($a, 30)['status']);
        $this->assertSame(0, OdooSalesOrder::count());
        $lock->release();

        $this->artisan('hub:odoo-sync', ['--connection' => $a->id, '--seconds' => 30])->assertSuccessful();
        $this->assertSame(1, OdooSalesOrder::count());
        $this->artisan('hub:odoo-sync', ['--entity' => 'nope'])->assertExitCode(2);

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $hub->id, false, 'إيقاف');
        $this->odooCalls = [];
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame([], $this->odooCalls);
    }

    public function test_a_dead_account_does_not_stop_the_others_and_shows_in_the_heartbeat(): void
    {
        $a = $this->odooHost(self::A);
        $b = $this->odooHost(self::B);
        $this->odooOrder(self::B, 1, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        $this->openOdoo($b);
        $this->odooBefore = fn (array $c) => $c['host'] === self::A ? throw new \Illuminate\Http\Client\ConnectionException('timeout') : null;
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame(1, OdooSalesOrder::count());
        $this->assertSame('fail', setting('heartbeat.odoo-sync.meta')['result']);
        $this->artisan('hub:odoo-sync', ['--connection' => $a->id])->assertFailed();
    }

    public function test_the_account_that_waited_longest_goes_first(): void
    {
        $conns = [$this->odooHost(self::A), $this->odooHost(self::B)];
        foreach ($conns as $c) $this->openOdoo($c);
        foreach ([0, 1] as $ran) {
            OdooSyncRun::query()->delete();
            MirrorSync::run($conns[$ran], 30);
            $this->travel(5)->minutes();
            $this->odooCalls = [];
            $this->artisan('hub:odoo-sync')->assertSuccessful();
            $this->assertSame([self::B, self::A][$ran], $this->odooCalls[0]['host'], 'من لم يُشغَّل قطّ تأخّر');
        }
    }

    public function test_a_company_that_appears_later_is_unknown_until_its_history_is_read(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $this->odooPut(self::A, 'res.company', 2, ['name' => 'ثانية', 'currency_id' => [9, 'KWD']]);
        $this->odooOrder(self::A, 50, '2025-01-01 10:00:00', '9', ['company_id' => [2, 'x']], '2025-01-01 10:00:00');
        $this->travel(1)->hours();
        $hub2 = $this->openOdoo($a, 2);
        $this->assertSame('never', $this->fresh($hub2)['state'], 'تاريخُها لم يُقرأ والرقمُ يقول صفراً');
        MirrorSync::run($a, 30);
        $this->assertSame('ok', $this->fresh($hub2)['state']);
        $this->assertSame(2, OdooSalesOrder::count());
    }

    public function test_pointing_the_connection_at_another_server_retires_the_old_rows(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $this->odooOrder(self::A, 2, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $lock = Cache::lock('odoo-sync:' . $a->id, 60);
        $lock->get();
        $edit = ['name' => 'ن', 'url' => $a->url, 'db' => 'other', 'username' => $a->username];
        $this->actingAs($this->owner)->put(route('integrations.odoo.update', $a->id), $edit)->assertSessionHasErrors('conn');
        $this->assertSame('d', $a->fresh()->db, 'تبدّلت القاعدةُ والتشغيلةُ القديمةُ تكتب');
        $lock->release();
        $this->put(route('integrations.odoo.update', $a->id), ['db' => 'd', 'url' => $a->url . '/'] + $edit)->assertSessionHasNoErrors();
        $this->assertSame(2, OdooSalesOrder::whereNull('removed_at')->count(), 'شرطةٌ مائلةٌ ليست خادماً آخر');
        $this->put(route('integrations.odoo.update', $a->id), $edit)->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame(0, OdooSalesOrder::whereNull('removed_at')->count());
        $this->assertNull(OdooCompany::sole()->company_id);
        $this->assertFalse(MirrorSync::wanted($a->fresh()));
        unset($this->odoo[self::A]['sale.order'][2]);
        $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $this->assertSame([1], OdooSalesOrder::whereNull('removed_at')->pluck('odoo_id')->map('intval')->all());
    }
}
