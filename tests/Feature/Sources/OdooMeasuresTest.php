<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\HubNotification;
use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooInvoice;
use App\Models\Mirror\OdooLedgerLine;
use App\Models\Mirror\OdooPayment;
use App\Models\Mirror\OdooPurchaseOrder;
use App\Models\Mirror\OdooReconcile;
use App\Models\Mirror\OdooStockLevel;
use App\Models\OdooConnection;
use App\Models\Role;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\SourceCheck;
use App\Support\Sources\SourceMonths;
use App\Support\Sources\SourceQuality;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesOdooServer;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** المطابقةُ بمقاييسها كلِّها: ما له شهرٌ يُقابَل بشهره، وما لا تاريخَ له في أودو يُقابَل كما هو، وما لا نحمله يُقال */
class OdooMeasuresTest extends TestCase
{
    use FakesOdooServer, InteractsWithMobileAuth;

    private const A = 'a.example.com';
    private const BOOKS = 'sources.odoo_books';
    private const SUPPLY = 'sources.odoo_supply';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
    }

    /** فواتيرُ بضريبتها، ودفعتان، وأمرا شراء، ومخزون، وذممٌ سُوّي بعضُها */
    private function odooBooks(): OdooConnection
    {
        $c = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['باء', 'KWD']]);
        $h = self::A;
        $this->odooInvoice($h, 9, 'out_invoice', '2026-01-15', '6');
        $this->odooInvoice($h, 10, 'out_invoice', '2026-02-05', '70', ['amount_tax' => 3.5]);
        $this->odooInvoice($h, 11, 'out_invoice', '2026-02-07', '30.125');
        $this->odooInvoice($h, 12, 'out_refund', '2026-02-08', '20', ['amount_tax' => 1.0]);
        $this->odooInvoice($h, 13, 'in_invoice', '2026-02-09', '44');
        $this->odooInvoice($h, 14, 'out_receipt', '2026-02-09', '9');
        $this->odooInvoice($h, 15, 'out_invoice', '2026-02-09', '8000', ['company_id' => [2, 'x']]);
        $this->odooPayment($h, 1, '2026-02-12', '25', ['move_id' => [40, 'x']]);
        $this->odooPayment($h, 2, '2026-02-13', '11.5', ['payment_type' => 'outbound', 'partner_type' => 'supplier']);
        $this->odooPurchase($h, 1, '2026-02-28 21:30:00', '500');   // مارس بتوقيت المنشأة
        $this->odooPurchase($h, 2, '2026-02-20 08:00:00', '60', ['currency_id' => [2, 'USD']]);
        $this->odooQuant($h, 1, 40, '12');
        $this->odooQuant($h, 2, 40, '3.5', ['location_id' => [9, 'WH/Two']]);
        $this->odooAccount($h, 1, '1200', 'asset_receivable');
        $this->odooAccount($h, 2, '4000', 'income');
        $this->odooAccount($h, 3, '2100', 'liability_payable');
        $this->odooAccount($h, 4, '1100', 'asset_cash');
        $this->odooEntry($h, 30, '2026-02-05', [301 => [1, '100', '0'], 302 => [2, '0', '100']]);
        $this->odooEntry($h, 31, '2026-01-06', [311 => [1, '40', '0'], 312 => [2, '0', '40']]);
        $this->odooEntry($h, 32, '2026-02-07', [321 => [2, '75', '0'], 322 => [3, '0', '75']]);
        $this->odooEntry($h, 40, '2026-02-12', [401 => [4, '25', '0'], 402 => [1, '0', '25']]);
        $this->odooEntry($h, 41, '2026-02-13', [411 => [4, '40', '0'], 412 => [1, '0', '40']]);
        $this->odooReconcile($h, 1, 301, 402, '25', '2026-02-12');
        $this->odooReconcile($h, 2, 311, 412, '40', '2026-02-13');   // أُقفل السطران: خرجا من المتبقّي

        return $c;
    }

    /** مستوردةٌ كلُّها ومقارَنة */
    private function imported(): array
    {
        $c = $this->odooBooks();
        $hub = $this->openOdoo($c, areas: [self::BOOKS, self::SUPPLY]);
        MirrorSync::run($c, 60);

        return [$c, $hub];
    }

    private function checkOf(string $measure, string $from = '2026-02-01'): array
    {
        $c = OdooCheck::where('measure', $measure)->when(! isset(SourceCheck::AS_NOW[$measure]), fn ($q) => $q->where('from_day', $from))->sole();

        return [$c->status, (int) $c->missing, (int) $c->extra, (int) $c->changed];
    }

    private function role(string $key, array $modules, array $companies = [], array $fields = []): User
    {
        $matrix = array_fill_keys($modules, ['v' => 1]);
        foreach ($fields as $m) $matrix[$m]['fieldsec'] = 1;
        $role = Role::create(['name' => $key, 'scope' => 'all', 'flags' => [], 'matrix' => $matrix]);

        return User::create(['name' => $key, 'email' => $key . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    public function test_every_measure_agrees_and_the_invoiced_total_is_the_sales_one(): void
    {
        [$c, $hub] = $this->imported();
        $this->odooCalls = [];
        $r = SourceCheck::run($c, 60);
        $this->assertSame([0, 0, 0, null], [$r['differs'], $r['moved'], $r['left'], $r['error']]);
        $this->assertSame([], array_filter($this->odooCalls, fn ($x) => $x['method'] === 'search_read'), 'اتّفقا فلا حاجةَ إلى المعرّفات');
        foreach (['invoices', 'ledger', 'payments', 'purchases', 'receivable', 'payable', 'stock'] as $m) $this->assertSame(['agrees', 0, 0, 0], $this->checkOf($m), $m);

        // المتبقّي كما هو: مدينٌ لم يُسوَّ كلُّه، ودائنٌ يُكتب موجباً، والمقفلُ خارجَه
        $now = fn (string $m) => [OdooCheck::where('measure', $m)->sole()->totals[0]['source'], OdooCheck::where('measure', $m)->sole()->totals[0]['mirror'], (int) OdooCheck::where('measure', $m)->sole()->source_count];
        $this->assertSame([['75', '75', 1], ['75', '75', 1], ['15.5', '15.5', 2]], [$now('receivable'), $now('payable'), $now('stock')]);

        // رقمُ الشهر هنا هو رقمُ «مبيعات الشركة» نفسُه: ٧٠ + ٣٠٫١٢٥ − ٢٠، بلا إيصالٍ ولا شركةٍ أخرى
        $feb = $this->month($hub, 'invoiced', '2026-02-01');
        $sales = SalesMetrics::compare($this->owner, new SalesQuestion(MetricRegistry::INVOICED, $hub->id, '2026-02-01', '2026-02-28'));
        $this->assertSame(['80.125', '80.125', '0.000', 'agrees'], [$feb['source'], $feb['mirror'], $feb['diff'], $feb['state']]);
        $this->assertSame('80.125', $sales->current);
        $this->assertSame('2.500', $this->month($hub, 'sales_tax', '2026-02-01')['source']);
        $this->assertSame(['25.000', '11.500'], [$this->month($hub, 'paid_in', '2026-02-01')['source'], $this->month($hub, 'paid_out', '2026-02-01')['source']]);
        $this->assertSame([['USD', '60.00']], array_map(fn ($x) => [$x['currency'], $x['source']], array_values(array_filter(SourceMonths::of($this->owner, $hub->id, 'purchases')['rows'], fn ($x) => $x['day'] === '2026-02-01'))), 'أمرُ مارس بتوقيت المنشأة عُدّ في فبراير');
        $this->actingAs($this->owner)->get(route('sources.months', ['company' => $hub->id]))->assertOk()->assertSee('المفوتر قبل الضريبة')->assertSee('80.125')->assertSee('لا فرقَ حقيقيّ')->assertDontSee('مختلف')->assertSee('2026-02');
        $this->get(route('sources.quality', ['company' => $hub->id]))->assertOk()->assertSee('المتبقّي لنا على العملاء')->assertSee('قيمةُ المخزون لا تُقابَل')->assertDontSee('لا تُقارَن بعد');
    }

    private function month(Company $hub, string $figure, string $day): array
    {
        return array_values(array_filter(SourceMonths::of($this->owner, $hub->id, $figure)['rows'], fn ($x) => $x['day'] === $day))[0];
    }

    public function test_one_row_removed_here_is_one_missing_in_its_measure(): void
    {
        [$c, $hub] = $this->imported();
        OdooInvoice::where('odoo_id', 11)->delete();
        OdooPayment::where('odoo_id', 2)->delete();
        OdooPurchaseOrder::where('odoo_id', 2)->delete();
        OdooStockLevel::where('odoo_id', 2)->delete();
        OdooLedgerLine::where('odoo_id', 322)->delete();
        SourceCheck::run($c, 60);
        foreach (['invoices', 'payments', 'purchases', 'stock', 'ledger', 'payable'] as $m) $this->assertSame(['differs', 1, 0, 0], $this->checkOf($m), $m);
        $this->assertSame(['agrees', 0, 0, 0], $this->checkOf('receivable'));

        // الفرقُ برقمه في الشهر الذي يخصّه، والأنواعُ الأخرى تطابق وتقول ما في سجلاتها
        $feb = $this->month($hub, 'invoiced', '2026-02-01');
        $this->assertSame(['80.125', '50.000', '-30.125', 'differs'], [$feb['source'], $feb['mirror'], $feb['diff'], $feb['state']]);
        $tax = $this->month($hub, 'sales_tax', '2026-02-01');
        $this->assertSame(['0.000', 'agrees'], [$tax['diff'], $tax['state']]);
        $this->assertStringContainsString('1 في أودو وليست عندنا', $tax['text']);
        $this->assertSame(['75.000', '0.000', '-75.000'], [$this->month($hub, 'payable', '2026-03-10')['source'], $this->month($hub, 'payable', '2026-03-10')['mirror'], $this->month($hub, 'payable', '2026-03-10')['diff']]);

        // تنبيهٌ لكلِّ مجال، وبلا مبلغٍ في نصّه
        $this->assertSame(4, SourceCheck::tell());
        $alerts = DB::table('alert_instances')->where('domain', SourceCheck::DOMAIN)->orderBy('dedup_key')->get();
        $this->assertSame(array_map(fn ($p) => SourceCheck::key($p, $hub->id), ['books', 'purchases', 'sales', 'stock']), $alerts->pluck('dedup_key')->all());
        foreach ($alerts as $x) foreach (['30.125', '11.5', '75'] as $amount) $this->assertStringNotContainsString($amount, $x->title . $x->body);
        $this->actingAs($this->owner)->get(route('sources.months', ['company' => $hub->id, 'figure' => 'invoiced']))->assertOk()->assertSee('−30.125', false)->assertSee('مختلف');
    }

    public function test_open_balances_tell_a_late_settlement_from_a_lost_one(): void
    {
        [$c] = $this->imported();
        // سُوّي الباقي في أودو بعد آخر استيراد، ولم يُمسّ وقتُ تعديل السطرين
        $this->travel(1)->hours();
        $this->odooEntry(self::A, 42, '2026-03-10', [421 => [4, '75', '0'], 422 => [1, '0', '75']], [], '2026-03-10 09:50:00');
        $this->odooReconcile(self::A, 3, 301, 422, '75', '2026-03-10', '2026-03-10 09:50:00');
        SourceCheck::run($c, 60, true);
        $this->assertSame(['moved', 0, 0, 0], $this->checkOf('receivable'));
        MirrorSync::run($c, 60);
        SourceCheck::run($c, 60, true);
        $this->assertSame(['agrees', 0, 0, 0], $this->checkOf('receivable'));
        $this->assertSame(0, (int) OdooCheck::where('measure', 'receivable')->sole()->source_count);

        // وتسويةٌ ضاعت من عندنا فرقٌ حقيقيّ: طرفاها يبقيان مفتوحين هنا وهما مقفلان هناك
        OdooReconcile::where('odoo_id', 2)->delete();
        SourceCheck::run($c, 60, true);
        $this->assertSame(['differs', 0, 0, 2], $this->checkOf('receivable'));
        $this->assertSame(1, OdooCheck::where('measure', 'receivable')->count(), 'صفٌّ واحدٌ لما يُقابَل كما هو');

        // وضيقُ الوقت لا يمحو ما عُرف ولا يُغلق تنبيهَه
        SourceCheck::tell();
        SourceCheck::run($c, 0, true);
        $this->assertSame('differs', $this->checkOf('receivable')[0]);
        $this->odooDeny[self::A . '|account.move.line'] = 'Access Denied';
        SourceCheck::run($c, 60, true);
        SourceCheck::tell();
        $this->assertSame('differs', $this->checkOf('receivable')[0]);
        $this->assertNotSame('resolved', DB::table('alert_instances')->where('dedup_key', 'like', 'sources.check:books:%')->value('status'));
    }

    public function test_an_older_odoo_asks_by_the_account_purpose(): void
    {
        $c = $this->odooBooks();
        foreach ([1 => ['receivable', 'asset'], 2 => ['other', 'income'], 3 => ['payable', 'liability'], 4 => ['liquidity', 'asset']] as $id => [$purpose, $group]) {
            $this->odoo[self::A]['account.account'][$id] += ['internal_type' => $purpose, 'internal_group' => $group, 'company_id' => [1, 'x']];
        }
        $this->odooLacks[self::A . '|account.account'] = ['account_type', 'company_ids'];
        $this->odooExtra['account.account'] = ['internal_type', 'internal_group', 'company_id'];
        $this->openOdoo($c, areas: [self::BOOKS]);
        MirrorSync::run($c, 60);
        $r = SourceCheck::run($c, 60);
        $this->assertNull($r['error']);
        $this->assertSame([['agrees', 0, 0, 0], ['agrees', 0, 0, 0]], [$this->checkOf('receivable'), $this->checkOf('payable')]);
        $this->assertSame('75', OdooCheck::where('measure', 'receivable')->sole()->totals[0]['source']);
    }

    public function test_each_reader_sees_only_their_measures_and_companies(): void
    {
        [$c, $hub] = $this->imported();
        OdooPayment::where('odoo_id', 2)->delete();
        OdooStockLevel::where('odoo_id', 2)->delete();
        OdooPurchaseOrder::where('odoo_id', 2)->delete();
        $other = $this->openOdoo($c, 2);
        SourceCheck::run($c, 60);
        $seller = $this->role('seller', ['fin'], [$hub->id]);
        $keeper = $this->role('keeper', ['fin', 'stock'], [$hub->id]);
        $booker = $this->role('booker', ['fin', 'entries', 'accounts2', 'banks'], [$hub->id], ['banks']);
        $noCash = $this->role('nocash', ['fin', 'entries', 'accounts2', 'banks'], [$hub->id]);
        $foreign = $this->role('foreign', ['fin', 'entries', 'accounts2', 'stock', 'purchases'], [$other->id]);
        $this->artisan('hub:odoo-check')->assertSuccessful();

        $keys = fn (User $u) => array_keys(SourceMonths::figures($u, $hub->id));
        $this->assertSame(['invoiced', 'sales_tax', 'orders', 'products', 'customers'], $keys($seller));
        $this->assertSame(['invoiced', 'sales_tax', 'orders', 'stock', 'products', 'customers'], $keys($keeper));
        $this->assertContains('receivable', $keys($booker));
        $this->assertSame([], $keys($foreign));
        $this->assertNull(SourceMonths::of($seller, $hub->id, 'stock'));
        $this->actingAs($seller)->get(route('sources.months', ['company' => $hub->id, 'figure' => 'debit']))->assertNotFound();
        $this->actingAs($foreign)->get(route('sources.months', ['company' => $hub->id]))->assertNotFound();
        $this->actingAs($this->role('plain', ['projects', 'stock']))->get(route('sources.months'))->assertForbidden();

        // من حُجب عنه رصيدُ البنوك يعرف أن الدفعات لا تطابق، ولا يقرأ مبالغَها: الداخلُ ناقصُ الخارج حركةُ نقد
        $payments = fn (User $u) => collect(SourceQuality::rows($u, $hub->id))->firstWhere('key', 'payments')['check'][0];
        $this->assertSame([1, false, []], [$payments($noCash)['differs'], $payments($noCash)['amounts'], $payments($noCash)['months'][0]['totals']]);
        $this->assertNotSame([], $payments($booker)['months'][0]['totals'] ?? []);
        $this->assertNotContains('paid_in', $keys($noCash));
        $this->assertMaskedValueAbsent('11.500', $this->actingAs($noCash)->get(route('sources.quality', ['company' => $hub->id]))->assertOk()->assertSee('المبالغُ محجوبةٌ عن حسابك')->getContent());

        // والتنبيهُ لأهل مجاله وحدَهم، نصّاً وإشعاراً
        $sees = fn (User $u) => AlertFindings::visible(DB::table('alert_instances'), $u)->where('domain', SourceCheck::DOMAIN)->orderBy('dedup_key')->pluck('module')->all();
        $this->assertSame([[], ['stock'], ['entries'], []], [$sees($seller), $sees($keeper), $sees($booker), $sees($foreign)]);
        $n = HubNotification::where('user_id', $keeper->id)->where('link', 'like', '%area=stock%')->sole();
        $this->assertFalse(NotificationLink::withheld($keeper, $n));
        CompanyFeatures::set($this->owner, self::SUPPLY, $hub->id, false, 'إيقاف');
        $this->assertTrue(NotificationLink::withheld($keeper->fresh(), $n));
        $this->assertSame([], $sees($keeper->fresh()));
        $this->assertNotContains('stock', $keys($keeper->fresh()));
    }

    public function test_the_phone_reads_the_same_rows(): void
    {
        [$c, $hub] = $this->imported();
        OdooInvoice::where('odoo_id', 11)->delete();
        SourceCheck::run($c, 60);
        $this->owner->forceFill(['password_changed_at' => now()])->saveQuietly();   // كُتبت بالساعة الحقيقيّة قبل تثبيت الوقت
        $as = function (User $u): static {
            $this->app['auth']->forgetGuards();

            return $this->flushHeaders()->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
        };
        $get = fn (string $path): TestResponse => $this->getJson('/api/mobile/v1/' . $path);
        $as($this->owner);
        $all = $get('ops/sources?company=' . $hub->id)->assertOk()->json('data');
        $this->assertSame(['orders', 'invoices', 'ledger', 'payments', 'stock', 'purchases', 'products', 'customers'], array_column($all['parts'], 'key'));
        $this->assertSame([1, 'invoiced'], [$all['parts'][1]['check'][0]['differs'], $all['parts'][1]['open']]);
        $months = $get('ops/sources/months?figure=invoiced&company=' . $hub->id)->assertOk()->json('data');
        $this->assertSame(['80.125', '50.000', '-30.125', 'differs', ['source' => 4, 'mirror' => 3]], [$months['rows'][0]['source'], $months['rows'][0]['mirror'], $months['rows'][0]['diff'], $months['rows'][0]['state'], $months['rows'][0]['records']]);
        $as($this->role('seller', ['fin'], [$hub->id]));
        $get('ops/sources/months?figure=debit&company=' . $hub->id)->assertNotFound();
        $as($this->role('plain', ['projects']));
        $get('ops/sources')->assertForbidden();
    }

    /** A-030: صنفٌ أو عميلٌ ضاع من عندنا نقصٌ بواحد، وما أُضيف في أودو بعد آخر استيراد يلحقه التالي، وما حُذف هناك ليس زيادة */
    public function test_a_product_or_a_customer_lost_here_is_one_missing(): void
    {
        $item = fn (int $id, string $at) => $this->odooPut(self::A, 'product.product', $id, ['name' => 'صنف ' . $id, 'default_code' => 'P' . $id, 'categ_id' => false, 'active' => true], $at);
        $c = $this->odooBooks();
        $item(40, '2026-01-01 00:00:00');
        $item(41, '2026-01-01 00:00:00');
        $this->odooPut(self::A, 'res.partner', 5, ['name' => 'عميل خمسة', 'country_id' => false, 'commercial_partner_id' => [5, 'x']]);
        $hub = $this->openOdoo($c, areas: [self::BOOKS, self::SUPPLY]);
        MirrorSync::run($c, 60);
        SourceCheck::run($c, 60);
        $this->assertSame([['agrees', 0, 0, 0], ['agrees', 0, 0, 0]], [$this->checkOf('products'), $this->checkOf('partners')]);
        $n = (int) OdooCheck::where('measure', 'products')->sole()->source_count;
        $this->assertGreaterThan(0, $n);

        \App\Models\Mirror\OdooProduct::where('connection_id', $c->id)->where('odoo_id', 40)->delete();
        \App\Models\Mirror\OdooPartner::where('connection_id', $c->id)->where('odoo_id', 5)->delete();
        SourceCheck::run($c, 60, true);
        $this->assertSame([['differs', 1, 0, 0], ['differs', 1, 0, 0]], [$this->checkOf('products'), $this->checkOf('partners')]);
        $row = SourceMonths::of($this->owner, $hub->id, 'products');
        $this->assertFalse($row['money']);
        $this->assertSame([(string) $n, (string) ($n - 1), '-1', null], [$row['rows'][0]['source'], $row['rows'][0]['mirror'], $row['rows'][0]['diff'], $row['rows'][0]['currency']]);
        $this->assertSame(1, SourceCheck::tell());
        $this->assertStringContainsString('عدد الأصناف: 1 في أودو وليست عندنا', (string) DB::table('alert_instances')->where('dedup_key', SourceCheck::key('sales', $hub->id))->value('body'));
        $this->actingAs($this->owner)->get(route('sources.quality', ['company' => $hub->id]))->assertOk()->assertSee('عدد الأصناف')->assertSee('عدد العملاء في الأوامر والفواتير');

        $this->travel(1)->hours();
        $item(40, '2026-03-10 09:50:00');
        MirrorSync::run($c, 60);
        SourceCheck::run($c, 60, true);
        $this->assertSame(['agrees', 'agrees'], [$this->checkOf('products')[0], $this->checkOf('partners')[0]]);
        $item(77, '2026-03-10 10:50:00');
        SourceCheck::run($c, 60, true);
        $this->assertSame(['moved', 0, 0, 0], $this->checkOf('products'));
        unset($this->odoo[self::A]['product.product'][77], $this->odoo[self::A]['product.product'][40]);
        SourceCheck::run($c, 60, true);
        $this->assertSame(['agrees', 0, 0, 0], $this->checkOf('products'), 'محذوفٌ في أودو يبقى اسمُه هنا');
    }
}
