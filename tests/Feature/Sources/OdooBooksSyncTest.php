<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\Mirror\OdooAccount;
use App\Models\Mirror\OdooJournal;
use App\Models\Mirror\OdooLedgerLine;
use App\Models\Mirror\OdooPartner;
use App\Models\Mirror\OdooPayment;
use App\Models\Mirror\OdooProduct;
use App\Models\Mirror\OdooPurchaseOrder;
use App\Models\Mirror\OdooPurchaseOrderLine;
use App\Models\Mirror\OdooReconcile;
use App\Models\Mirror\OdooSalesOrder;
use App\Models\Mirror\OdooStockLevel;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorFreshness;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\MethodAllowlist;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** استيرادُ الدفتر والدفعات والمخزون والمشتريات: لكلِّ شركةٍ قدرتُها، وكلُّ ما يتبدّل في أودو يصل */
class OdooBooksSyncTest extends TestCase
{
    use FakesOdooServer;

    private const A = 'a.example.com';
    private const B = 'b.example.com';
    private const BOOKS = 'sources.odoo_books';
    private const SUPPLY = 'sources.odoo_supply';
    private const AREA_MODELS = ['account.account', 'account.journal', 'account.payment', 'account.partial.reconcile', 'stock.quant', 'purchase.order', 'purchase.order.line'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
    }

    private function fresh(Company $c, string $group): array
    {
        return MirrorFreshness::for(MirrorScope::forCompany($c->id), $group);
    }

    private function alive(string $model): array
    {
        return $model::whereNull('removed_at')->orderBy('odoo_id')->pluck('odoo_id')->map('intval')->all();
    }

    /** ذمّةُ فاتورةٍ وقبضُها وتسويتُهما، في الشركة ١ */
    private function books(string $host = self::A): void
    {
        $this->odooAccount($host, 1, '1200', 'asset_receivable');
        $this->odooAccount($host, 2, '4000', 'income');
        $this->odooAccount($host, 3, '1010', 'asset_cash');
        $this->odooPut($host, 'account.journal', 1, ['name' => 'المبيعات', 'type' => 'sale', 'company_id' => [1, 'x'], 'currency_id' => false, 'default_account_id' => [2, 'x'], 'active' => true]);
        $this->odooEntry($host, 10, '2026-02-01', [101 => [1, '100.125', '0', ['partner_id' => [5, 'x'], 'date_maturity' => '2026-03-01']], 102 => [2, '0', '100.125']]);
        $this->odooEntry($host, 11, '2026-02-20', [111 => [3, '40', '0'], 112 => [1, '0', '40', ['partner_id' => [5, 'x']]]]);
        $this->odooReconcile($host, 900, 101, 112, '40', '2026-02-20');
        $this->odooPut($host, 'res.partner', 5, ['name' => 'عميل خمسة', 'country_id' => false]);
    }

    public function test_an_area_nobody_enabled_is_never_asked_for(): void
    {
        $a = $this->odooHost(self::A);
        $this->books();
        $this->odooQuant(self::A, 1, 40, '5');
        $hub = $this->openOdoo($a);
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);
        $this->assertSame([], array_intersect(array_column($this->odooCalls, 'model'), self::AREA_MODELS), 'سُئل أودو عن مجالٍ لم يُفعَّل');
        $this->assertSame(0, OdooLedgerLine::count());

        CompanyFeatures::set($this->owner, self::BOOKS, $hub->id, true, 'تجربة');
        $this->odooCalls = [];
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);
        $asked = array_unique(array_column($this->odooCalls, 'model'));
        $this->assertContains('account.payment', $asked);
        $this->assertNotContains('stock.quant', $asked);
        $this->assertNotContains('purchase.order', $asked);
        foreach ($this->odooCalls as $c) $this->assertContains($c['method'], MethodAllowlist::READ_ONLY);

        // إيقافُ المبيعات يوقف الدفاتر معها
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $hub->id, false, 'إيقاف');
        $this->odooCalls = [];
        $this->assertSame('off', MirrorSync::run($a, 30)['status']);
        $this->assertSame([], $this->odooCalls);
    }

    public function test_the_books_arrive_as_odoo_says_them_with_no_free_text(): void
    {
        $a = $this->odooHost(self::A);
        $this->books();
        $this->odooPut(self::A, 'account.move.line', 103, ['move_id' => [10, 'x'], 'company_id' => [1, 'x'], 'account_id' => false, 'display_type' => 'line_section', 'name' => 'عنوان']);
        $this->odooPayment(self::A, 70, '2026-02-20', '40');
        $this->odooPayment(self::A, 71, '2026-02-21', '9', ['paired_internal_transfer_payment_id' => [72, 'x'], 'state' => 'canceled']);
        $this->odooReconcile(self::A, 901, 111, 102, '1', false);
        $hub = $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        MirrorSync::run($a, 30);   // الأسماءُ تلحق في التشغيلة التالية

        $this->assertSame([101, 102, 111, 112], $this->alive(OdooLedgerLine::class), 'عنوانٌ بلا حسابٍ دخل الدفتر');
        $l = OdooLedgerLine::where('odoo_id', 101)->sole();
        $this->assertSame(['posted', 10, 'MISC/10', 'entry', 1, 1, 5, '2026-02-01', '2026-03-01', 'KWD'], [$l->state, (int) $l->move_odoo_id, $l->move_name, $l->move_type, (int) $l->account_odoo_id,
            (int) $l->journal_odoo_id, (int) $l->partner_odoo_id, substr($l->entry_day, 0, 10), substr($l->due_day, 0, 10), $l->currency_code]);
        $this->assertSame([100.125, 0.0], [(float) $l->debit, (float) $l->credit]);
        $this->assertSame([['1200', 'asset_receivable'], ['4000', 'income'], ['1010', 'asset_cash']], OdooAccount::orderBy('odoo_id')->get()->map(fn ($x) => [$x->code, $x->kind])->all());
        $this->assertSame(['sale', 2], [($j = OdooJournal::sole())->type, (int) $j->default_account_odoo_id]);
        $this->assertSame(['2026-02-20', '2026-02-20'], OdooReconcile::orderBy('odoo_id')->pluck('day')->map(fn ($d) => substr($d, 0, 10))->all(), 'تسويةٌ بلا تاريخٍ يومُها أحدثُ سطريها');
        $p = OdooPayment::orderBy('odoo_id')->get();
        $this->assertSame([['paid', 'inbound', 'customer', 0], ['cancel', 'inbound', 'customer', 1]], $p->map(fn ($x) => [$x->state, $x->direction, $x->party, (int) $x->internal_transfer])->all());
        $this->assertSame('عميل خمسة', OdooPartner::where('odoo_id', 5)->value('name'));

        $dump = '';
        foreach (['odoo_ledger_lines', 'odoo_payments', 'odoo_journals', 'odoo_accounts'] as $t) $dump .= DB::table($t)->get()->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['بيانٌ حرّ', 'مذكّرةٌ خاصّة'] as $x) $this->assertStringNotContainsString($x, $dump);
        $f = $this->fresh($hub, 'books');
        $this->assertSame(['ok', '2026-02-01', 0, []], [$f['state'], $f['since_day'], $f['held'], $f['absent']]);
        $this->assertSame(['ok', 'ok', 'never'], [$this->fresh($hub, 'aging')['state'], $this->fresh($hub, 'payments')['state'], $this->fresh($hub, 'stock')['state']]);
        $this->assertSame('2026-02-20', $this->fresh($hub, 'payments')['since_day']);
    }

    public function test_a_shared_account_keeps_each_companys_number_and_a_branch_uses_its_parents_chart(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['باء', 'USD'], 3 => ['فرعُ ألف', 'KWD']]);
        $this->odoo[self::A]['res.company'][3]['parent_id'] = [1, 'ألف'];
        $this->odooAccount(self::A, 1, 'x', 'income', ['company_ids' => [1, 2], 'codes' => [1 => '4000', 2 => '70-1', 3 => '4000']]);
        $this->odooAccount(self::A, 2, '5000', 'expense', ['company_ids' => [1]]);
        $one = $this->openOdoo($a, 1, areas: [self::BOOKS]);
        $this->openOdoo($a, 2, areas: [self::BOOKS]);
        $this->openOdoo($a, 3, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        MirrorSync::run($a, 30);
        $codes = OdooAccount::query()->join('odoo_companies as c', 'c.id', '=', 'odoo_accounts.odoo_company_id')->where('odoo_accounts.odoo_id', 1)->orderBy('c.odoo_id')->pluck('code', 'c.odoo_id')->all();
        $this->assertSame([1 => '4000', 2 => '70-1', 3 => '4000'], $codes);
        foreach ($this->odooCalls as $c) if ($c['model'] === 'account.account' && $c['method'] !== 'fields_get') $this->assertCount(1, $c['kw']['context']['allowed_company_ids'], 'سُئل عن شركتين معاً فجاء رقمُ الأولى');

        // خرج الحسابُ من شركةٍ وبقي في أخرى
        $this->odoo[self::A]['account.account'][1]['company_ids'] = [2];
        $this->travel(21)->hours();
        MirrorSync::run($a, 30);
        $this->assertSame([1, 2], [OdooAccount::where('odoo_id', 1)->whereNull('removed_at')->count(), OdooAccount::where('odoo_id', 2)->whereNull('removed_at')->count()]);
        $this->assertNotNull(OdooAccount::where('odoo_id', 1)->where('odoo_company_id', MirrorScope::forCompany($one->id)->sole()->id)->value('removed_at'));
    }

    public function test_the_ledger_stops_in_the_middle_and_goes_on_without_loss_or_duplicates(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooAccount(self::A, 1, '1', 'income');
        for ($m = 1; $m <= 5; $m++) {
            $lines = [];
            for ($i = 0; $i < 405; $i++) $lines[$m * 1000 + $i] = [1, '1', '0'];
            $this->odooEntry(self::A, $m, '2026-02-01', $lines);
        }
        $hub = $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 60, 'accounts');

        $boom = true;
        OdooSyncCursor::saving(function (OdooSyncCursor $c) use (&$boom) {
            if ($boom && $c->entity === 'ledger@1' && (int) $c->cursor_odoo_id > 4000) throw new \Error('انقطاع');
        });
        MirrorSync::run($a, 60, 'ledger');
        $this->assertSame(1000, OdooLedgerLine::count(), 'نصفُ صفحةٍ بقي بلا مؤشّر');
        $this->assertSame('never', $this->fresh($hub, 'books')['state'], 'الناقصُ ظهر كاملاً');

        $boom = false;
        $this->odooCalls = [];
        $this->assertSame('done', MirrorSync::run($a, 60, 'ledger')['status']);
        $first = collect($this->odooCalls)->first(fn ($c) => $c['model'] === 'account.move.line' && $c['method'] === 'search_read');
        $this->assertSame(['id', '>', 3189], $first['args'][0][0], 'بدأ من أوّل القراءة لا من موضعه');
        MirrorSync::run($a, 60, 'ledger');
        $this->assertSame(2025, OdooLedgerLine::count());
        $this->assertSame('ok', $this->fresh($hub, 'books')['state']);
        OdooSyncCursor::flushEventListeners();
        OdooSyncCursor::clearBootedModels();
    }

    public function test_a_long_ledger_never_delays_the_sales(): void
    {
        $a = $this->odooHost(self::A);
        $lines = [];
        for ($i = 1; $i <= 2100; $i++) $lines[$i] = [1, '1', '0'];
        $this->odooEntry(self::A, 1, '2026-02-01', $lines);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        $hub = $this->openOdoo($a, areas: [self::BOOKS]);
        $this->odooBefore = fn (array $c) => $c['model'] === 'account.move.line' && in_array(['account_id', '!=', false], $c['args'][0] ?? [], true) && $c['method'] === 'search_read' ? usleep(1_600_000) : null;
        $this->assertSame('partial', MirrorSync::run($a, 2)['status']);
        $this->assertSame(['ok', 'never'], [$this->fresh($hub, 'orders')['state'], $this->fresh($hub, 'books')['state']]);
        $this->travel(15)->minutes();
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '7', [], '2026-03-10 09:10:00');
        MirrorSync::run($a, 2);
        $this->assertSame(7.0, (float) OdooSalesOrder::sole()->amount_untaxed, 'الدفترُ حجب المبيعات');
        $this->assertGreaterThan(1000, OdooLedgerLine::count());
    }

    public function test_an_entry_changed_while_its_ledger_is_being_read_is_whole_at_the_end(): void
    {
        $a = $this->odooHost(self::A);
        $lines = [];
        for ($i = 1; $i <= 1100; $i++) $lines[$i] = [1, '1', '0'];
        $this->odooEntry(self::A, 1, '2026-02-01', $lines);
        $this->odooEntry(self::A, 2, '2026-02-01', [5 => [1, '10', '0'], 2000 => [2, '0', '10']]);
        $this->openOdoo($a, areas: [self::BOOKS]);
        $done = false;
        $this->odooBefore = function (array $c) use (&$done) {
            if ($done || $c['model'] !== 'account.move.line' || ($c['args'][0][0] ?? null) !== ['id', '>', 1000]) return;
            $done = true;   // قُرئ سطرُ القيد ٢ الأوّل بعشرة، ثم صار القيدُ بعشرين قبل قراءة سطره الثاني
            foreach ([5 => ['debit' => 20.0], 2000 => ['credit' => 20.0]] as $id => $v) $this->odoo[self::A]['account.move.line'][$id] = $v + $this->odoo[self::A]['account.move.line'][$id];
            $this->odoo[self::A]['account.move'][2]['write_date'] = '2026-03-10 09:00:30';
        };
        MirrorSync::run($a, 60, 'ledger');
        $this->assertTrue($done);
        $two = OdooLedgerLine::where('move_odoo_id', 2);
        $this->assertSame([20.0, 20.0], [(float) (clone $two)->sum('debit'), (float) $two->sum('credit')], 'نصفُ القيد قديمٌ ونصفُه جديد');
    }

    public function test_an_entry_put_back_to_draft_a_deleted_line_and_an_undone_match_all_arrive(): void
    {
        $a = $this->odooHost(self::A);
        $this->books();
        $this->odooEntry(self::A, 12, '2026-02-25', [121 => [3, '6', '0'], 122 => [2, '0', '4'], 123 => [2, '0', '2']]);
        $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        $this->assertSame(7, OdooLedgerLine::where('state', 'posted')->count());

        $this->travel(30)->minutes();
        // حالُ القيد على رأسه: وقتُ تعديل السطور لم يتبدّل
        $this->odoo[self::A]['account.move'][11] = ['state' => 'draft', 'write_date' => '2026-03-10 09:20:00'] + $this->odoo[self::A]['account.move'][11];
        unset($this->odoo[self::A]['account.partial.reconcile'][900], $this->odoo[self::A]['account.move.line'][123]);
        $this->odoo[self::A]['account.move.line'][122]['credit'] = 6.0;
        $this->odoo[self::A]['account.move'][12]['write_date'] = '2026-03-10 09:20:00';
        MirrorSync::run($a, 30);
        $this->assertSame(['draft', 'draft'], OdooLedgerLine::where('move_odoo_id', 11)->pluck('state')->all());
        $this->assertSame([], $this->alive(OdooReconcile::class), 'التسويةُ المفكوكةُ ما زالت تُنقص الذمّة');
        $this->assertNotContains(123, $this->alive(OdooLedgerLine::class));
        $q = fn (string $c) => (float) OdooLedgerLine::where('state', 'posted')->whereNull('removed_at')->sum($c);
        $this->assertSame([106.125, 106.125], [$q('debit'), $q('credit')]);

        // وعاد القيدُ مرحَّلاً بسطوره
        $this->travel(30)->minutes();
        $this->odoo[self::A]['account.move'][11] = ['state' => 'posted', 'write_date' => '2026-03-10 09:50:00'] + $this->odoo[self::A]['account.move'][11];
        MirrorSync::run($a, 30);
        $this->assertSame(146.125, $q('debit'));
        $this->assertSame(OdooLedgerLine::count(), OdooLedgerLine::distinct()->count('odoo_id'));
    }

    /** علامتا حساب التعليق: تُقرآن متى أعلنهما أودو، ويُعاد لهما ما استُورد قبلهما، وبلاهما `null` لا «لا» */
    public function test_the_suspense_account_and_the_reconcile_flag_are_read_when_odoo_has_them(): void
    {
        $a = $this->odooHost(self::A);
        $this->books();
        $this->odooPut(self::A, 'account.journal', 7, ['name' => 'البنك', 'type' => 'bank', 'company_id' => [1, 'x'], 'currency_id' => false, 'default_account_id' => [3, 'x'], 'suspense_account_id' => [9, 'معلّق'], 'active' => true]);
        $this->odooLacks[self::A . '|account.account'] = ['reconcile'];
        $this->odooLacks[self::A . '|account.journal'] = ['suspense_account_id'];
        $read = fn () => [OdooAccount::orderBy('odoo_id')->pluck('reconcile')->map(fn ($v) => $v === null ? null : (int) $v)->all(), OdooJournal::orderBy('odoo_id')->pluck('suspense_account_odoo_id')->map(fn ($v) => $v === null ? null : (int) $v)->all()];
        $this->openOdoo($a, areas: [self::BOOKS]);
        $this->assertSame([null, 'done'], [($r = MirrorSync::run($a, 30))['error'], $r['status']]);
        $this->assertSame([[null, null, null], [null, null]], $read());

        $this->odooLacks = [];
        foreach ([OdooAccount::class, OdooJournal::class, OdooSyncCursor::class] as $m) $m::query()->update(['transform_version' => 1]);   // كما استُورد قبل هذه النسخة
        $this->travel(25)->hours();   // قائمةُ الحقول تُسأل كلَّ يوم
        MirrorSync::run($a, 30);
        $this->assertSame([[1, 0, 0], [null, 9]], $read());
    }

    /** قائمةُ الحقول محفوظةٌ يوماً: لو حُفظت بلا نسخة القراءة لأُعيد الجلبُ بعد النشر بقائمة أمس، ثم لم يُعَد أبداً */
    public function test_a_field_added_by_a_new_version_is_asked_for_despite_yesterdays_list(): void
    {
        $a = $this->odooHost(self::A);
        $this->books();
        // ما حفظته النسخةُ السابقةُ قبل النشر بساعة
        foreach (['accounts', 'accounts:1'] as $k) \Illuminate\Support\Facades\Cache::put(\App\Support\Ops\Odoo::for($a)->cacheKey('fields:' . $k), ['id', 'name', 'code', 'write_date', 'account_type', 'company_ids', 'active'], 86400);
        $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        $this->assertSame([1, 0, 0], OdooAccount::orderBy('odoo_id')->pluck('reconcile')->map(fn ($v) => $v === null ? null : (int) $v)->all());
    }

    public function test_odoo_fifteen_says_it_in_older_words(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooLacks[self::A . '|account.account'] = ['account_type', 'company_ids', 'active'];
        $this->odooLacks[self::A . '|account.move.line'] = ['move_type'];
        $this->odooLacks[self::A . '|product.product'] = ['is_storable'];
        $this->odooLacks[self::A . '|sale.order'] = ['is_subscription', 'subscription_state', 'recurring_monthly', 'start_date', 'end_date', 'next_invoice_date'];
        $this->odooLacks[self::A . '|account.payment'] = ['paired_internal_transfer_payment_id'];
        $old = fn (int $id, string $label, string $purpose, string $group, array $x = []) => $this->odooPut(self::A, 'account.account', $id, $x + ['name' => 'ح' . $id, 'code' => (string) $id, 'company_id' => [1, 'x'],
            'user_type_id' => [$id, $label], 'internal_type' => $purpose, 'internal_group' => $group, 'deprecated' => false]);
        $old(1, 'Receivable', 'receivable', 'asset');
        $old(2, 'Cost of Revenue', 'other', 'expense');
        $old(3, 'مصروفٌ من وضعنا', 'other', 'expense', ['deprecated' => true]);
        $old(4, 'Income', 'other', 'liability');
        $this->odooEntry(self::A, 10, '2026-02-01', [101 => [1, '3', '0'], 102 => [2, '0', '3']], ['move_type' => 'in_invoice']);
        $this->odooPut(self::A, 'product.product', 40, ['name' => 'صنف', 'type' => 'product']);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '1');
        // حالُ الدفعة من قيدها: ترحيلُها لا يمسّ وقتَ تعديلها
        $this->odooEntry(self::A, 20, '2026-02-02', [], ['state' => 'draft']);
        $this->odooPayment(self::A, 70, '2026-02-02', '5', ['move_id' => [20, 'x'], 'is_internal_transfer' => false]);
        unset($this->odoo[self::A]['account.payment'][70]['state']);
        $this->withOlderFields(function () use ($a) {
            $this->openOdoo($a, areas: [self::BOOKS]);
            $this->assertSame([null, 'done'], [($r = MirrorSync::run($a, 30))['error'], $r['status']]);
            $this->assertSame(['asset_receivable', 'expense_direct_cost', null, null], OdooAccount::orderBy('odoo_id')->pluck('kind')->all());
            $this->assertSame([1, 1, 0, 1], OdooAccount::orderBy('odoo_id')->pluck('active')->map('intval')->all());
            $this->assertSame(['in_invoice'], OdooLedgerLine::distinct()->pluck('move_type')->all());
            $this->assertTrue((bool) OdooProduct::where('odoo_id', 40)->value('stockable'));
            $this->assertNull(OdooSalesOrder::sole()->is_subscription, 'لا تطبيقَ اشتراكاتٍ صار «ليس اشتراكاً»');
            $this->assertSame('draft', OdooPayment::sole()->state);

            $this->travel(30)->minutes();
            $this->odoo[self::A]['account.move'][20] = ['state' => 'posted', 'write_date' => '2026-03-10 09:20:00'] + $this->odoo[self::A]['account.move'][20];
            MirrorSync::run($a, 30);
            $this->assertSame(['posted', 0], [OdooPayment::sole()->state, (int) OdooPayment::sole()->internal_transfer]);
            foreach ($this->odooCalls as $c) if ($c['model'] === 'account.account' && $c['method'] === 'search_read') $this->assertArrayNotHasKey('lang', $c['kw']['context'], 'اسمُ النوع مترجماً لا يُعرف');
        });
    }

    private function withOlderFields(callable $work): void
    {
        $this->odooExtra = ['account.account' => ['company_id', 'user_type_id', 'internal_type', 'internal_group', 'deprecated'], 'account.payment' => ['is_internal_transfer']];
        $work();
    }

    public function test_an_app_that_is_not_installed_is_said_so_and_stops_nothing(): void
    {
        $a = $this->odooHost(self::A);
        unset($this->odoo[self::A]['stock.quant']);
        $this->odooPurchase(self::A, 1, '2026-02-01 22:30:00', '12');
        $hub = $this->openOdoo($a, areas: [self::SUPPLY]);
        $r = MirrorSync::run($a, 30);
        $this->assertSame(['done', null, 'absent'], [$r['status'], $r['error'], $r['entities']['stock@1']['status']]);
        $f = $this->fresh($hub, 'stock');
        $this->assertSame(['never', ['كميّات المخزون']], [$f['state'], $f['absent']], 'غيرُ المثبّت صار مخزوناً صفراً');
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame('ok', setting('heartbeat.odoo-sync.meta')['result']);

        $o = OdooPurchaseOrder::sole();
        $this->assertSame(['purchase', '2026-02-02', 12.0], [$o->state, substr($o->order_day, 0, 10), (float) $o->amount_untaxed]);
        $l = OdooPurchaseOrderLine::sole();
        $this->assertSame([$o->id, 'صنف أربعون', 4.0, 1.0], [$l->purchase_id, $l->name, (float) $l->quantity, (float) $l->received]);
        $this->assertSame(['ok', '2026-02-02'], [($p = $this->fresh($hub, 'purchases'))['state'], $p['since_day']]);

        // ثُبّت التطبيق
        $this->odoo[self::A]['stock.quant'] = [];
        $this->odooQuant(self::A, 1, 40, '5');
        MirrorSync::run($a, 30);
        $this->assertSame(['ok', []], [($f = $this->fresh($hub, 'stock'))['state'], $f['absent']]);

        // ورفضُ الصلاحية عطلٌ يُقال، ولا يوقف البقيّة
        $this->odooDeny[self::A . '|purchase.order'] = 'Access Denied';
        $r = MirrorSync::run($a, 30);
        $this->assertSame(['failed', 'failed', 'done'], [$r['status'], $r['entities']['purchases@1']['status'], $r['entities']['stock@1']['status']]);
    }

    public function test_only_internal_stock_counts_and_a_vanished_quantity_leaves_within_the_hour(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooQuant(self::A, 1, 40, '5', ['reserved_quantity' => 2.0]);
        $this->odooQuant(self::A, 2, 40, '3', ['location_id' => [9, 'WH/Stock/رفّ']]);
        $this->odooQuant(self::A, 3, 40, '-8', ['usage' => 'customer']);
        $this->openOdoo($a, areas: [self::SUPPLY]);
        MirrorSync::run($a, 30);
        $this->assertSame([1, 2], $this->alive(OdooStockLevel::class));
        $this->assertSame([2.0, 'WH/Stock'], [(float) ($s = OdooStockLevel::where('odoo_id', 1)->sole())->reserved, $s->location_name]);
        unset($this->odoo[self::A]['stock.quant'][2]);
        $this->travel(65)->minutes();
        MirrorSync::run($a, 30);
        $this->assertSame([1], $this->alive(OdooStockLevel::class), 'كميّةٌ نفدت وما زالت معدودة');
    }

    public function test_two_accounts_with_the_same_ids_and_a_company_that_is_not_enabled_stay_out(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['ألف الثانية', 'USD']]);
        $b = $this->odooHost(self::B);
        $this->books(self::A);
        $this->books(self::B);
        $this->odooEntry(self::A, 50, '2026-02-01', [501 => [1, '9', '0']], ['company_id' => [2, 'x']]);
        $this->openOdoo($a, 1, areas: [self::BOOKS]);
        $this->openOdoo($a, 2);
        $this->openOdoo($b, 1, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        MirrorSync::run($b, 30);
        $this->assertSame(8, OdooLedgerLine::count());
        $this->assertSame(2, OdooLedgerLine::where('odoo_id', 101)->distinct()->count('odoo_company_id'));
        $this->assertSame(0, OdooLedgerLine::where('odoo_id', 501)->count(), 'قُرئ دفترُ شركةٍ لم تُفعَّل فيه');
        foreach ($this->odooCalls as $c) {
            if ($c['method'] === 'fields_get' || ! in_array($c['model'], ['account.account', 'account.payment', 'account.partial.reconcile'], true)) continue;
            $this->assertSame([1], $c['kw']['context']['allowed_company_ids'], $c['model']);
        }

        // فكُّ تسويةٍ في حسابٍ لا يمسّ تسويةَ الآخر
        $this->travel(30)->minutes();
        unset($this->odoo[self::A]['account.partial.reconcile'][900]);
        $this->odoo[self::A]['account.move'][10]['write_date'] = '2026-03-10 09:20:00';
        MirrorSync::run($a, 30);
        MirrorSync::run($b, 30);
        $this->assertSame([$b->id], OdooReconcile::whereNull('removed_at')->pluck('connection_id')->all());
    }

    public function test_a_company_enabled_later_is_unknown_until_read_and_does_not_unsettle_the_others(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['باء', 'KWD']]);
        $this->books();
        $this->odooEntry(self::A, 50, '2020-01-05', [501 => [1, '9', '0'], 502 => [1, '0', '9']], ['company_id' => [2, 'x']], '2020-01-05 00:00:00');
        $one = $this->openOdoo($a, 1, areas: [self::BOOKS]);
        $two = $this->openOdoo($a, 2);
        MirrorSync::run($a, 30);
        $this->travel(1)->hours();
        CompanyFeatures::set($this->owner, self::BOOKS, $two->id, true, 'تجربة');
        $this->assertSame(['ok', 'never'], [$this->fresh($one, 'books')['state'], $this->fresh($two, 'books')['state']], 'الناقصُ ظهر كاملاً');
        MirrorSync::run($a, 30);
        $this->assertSame(['ok', '2020-01-05'], [($f = $this->fresh($two, 'books'))['state'], $f['since_day']]);

        // أُوقفت ثم أُعيدت: ما فاتها يُقرأ من حيث وقفت هي، لا من حيث وقف غيرُها
        CompanyFeatures::set($this->owner, self::BOOKS, $two->id, false, 'إيقاف');
        $this->travel(2)->days();
        $this->odooEntry(self::A, 51, '2026-03-11', [511 => [1, '4', '0']], ['company_id' => [2, 'x']], '2026-03-11 00:00:00');
        MirrorSync::run($a, 30);
        $this->assertSame(0, OdooLedgerLine::where('odoo_id', 511)->count());
        $this->travel(2)->days();
        MirrorSync::run($a, 30);
        CompanyFeatures::set($this->owner, self::BOOKS, $two->id, true, 'عودة');
        $this->assertSame('stale', $this->fresh($two, 'books')['state']);
        MirrorSync::run($a, 30);
        $this->assertSame([1, 'ok'], [OdooLedgerLine::where('odoo_id', 511)->count(), $this->fresh($two, 'books')['state']]);
    }

    public function test_a_mass_disappearance_from_the_books_is_refused(): void
    {
        $a = $this->odooHost(self::A);
        for ($m = 1; $m <= 60; $m++) $this->odooEntry(self::A, $m, '2026-02-01', [$m * 10 => [1, '1', '0'], $m * 10 + 1 => [2, '0', '1']]);
        for ($i = 1; $i <= 30; $i++) $this->odooPayment(self::A, $i, '2026-02-01', '1');
        $this->openOdoo($a, areas: [self::BOOKS]);
        MirrorSync::run($a, 60);
        $keep = $this->odoo[self::A];
        $this->odoo[self::A]['account.move.line'] = array_slice($keep['account.move.line'], 0, 10, true);
        $this->odoo[self::A]['account.payment'] = [];
        foreach (range(1, 60) as $m) $this->odoo[self::A]['account.move'][$m]['write_date'] = '2026-03-10 20:00:00';
        $this->travel(21)->hours();
        $r = MirrorSync::run($a, 60);
        $this->assertSame(['failed', 'failed'], [$r['entities']['ledger@1#ids']['status'], $r['entities']['payments@1#ids']['status']]);
        $this->assertSame([120, 30], [OdooLedgerLine::whereNull('removed_at')->count(), OdooPayment::whereNull('removed_at')->count()], 'صلاحيةٌ ضُيّقت بدت حذفاً');
        MirrorSync::run($a, 60, 'ledger', allowRemoval: true);
        $this->assertSame(10, OdooLedgerLine::whereNull('removed_at')->count());
    }

    public function test_subscriptions_come_with_the_order_and_old_rows_are_read_again_for_them(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '90', ['is_subscription' => true, 'subscription_state' => '3_progress', 'recurring_monthly' => 7.5, 'start_date' => '2026-01-01', 'end_date' => false, 'next_invoice_date' => '2026-04-01']);
        $this->odooOrder(self::A, 2, '2026-03-01 10:00:00', '5', ['is_subscription' => false]);
        $this->odooLine(self::A, 20, 1, '90');
        $this->odoo[self::A]['product.product'][40]['is_storable'] = true;
        $hub = $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $o = OdooSalesOrder::where('odoo_id', 1)->sole();
        $this->assertSame([1, '3_progress', 7.5, '2026-01-01', null, '2026-04-01'], [(int) $o->is_subscription, $o->subscription_state, (float) $o->recurring_monthly, substr($o->starts_day, 0, 10), $o->ends_day, substr($o->next_invoice_day, 0, 10)]);
        $this->assertSame(0, (int) OdooSalesOrder::where('odoo_id', 2)->value('is_subscription'));

        // حسابٌ استُورد قبل أن تُقرأ هذه الحقول
        OdooSalesOrder::query()->update(['is_subscription' => null, 'subscription_state' => null, 'transform_version' => 1]);
        OdooProduct::query()->update(['stockable' => null]);
        OdooSyncCursor::query()->update(['transform_version' => 1]);
        $this->travel(30)->minutes();
        $this->assertSame('ok', $this->fresh($hub, 'orders')['state']);
        MirrorSync::run($a, 30);
        $this->assertSame('3_progress', OdooSalesOrder::where('odoo_id', 1)->value('subscription_state'), 'القديمُ بقي «بلا اشتراك»');
        $this->assertTrue((bool) OdooProduct::sole()->stockable);
        $this->odooCalls = [];
        MirrorSync::run($a, 30);
        $q = collect($this->odooCalls)->first(fn ($c) => $c['model'] === 'sale.order' && $c['method'] === 'search_read');
        $this->assertSame('write_date', $q['args'][0][1][0], 'يُعاد من أوّله كلَّ مرّة');
    }

    public function test_a_bad_row_is_held_for_its_company_alone(): void
    {
        $a = $this->odooHost(self::A, [1 => ['ألف', 'KWD'], 2 => ['باء', 'KWD']]);
        $this->odooPayment(self::A, 1, '2026-02-01', '5', ['currency_id' => false]);
        $this->odooPayment(self::A, 2, '2026-02-01', '5', ['company_id' => [2, 'x']]);
        $one = $this->openOdoo($a, 1, areas: [self::BOOKS]);
        $two = $this->openOdoo($a, 2, areas: [self::BOOKS]);
        MirrorSync::run($a, 30);
        $this->assertSame('no_currency', OdooSyncReject::sole()->code);
        $this->assertSame([1, 0], [$this->fresh($one, 'payments')['held'], $this->fresh($two, 'payments')['held']]);
        $this->odoo[self::A]['account.payment'][1]['currency_id'] = [1, 'KWD'];
        MirrorSync::run($a, 30);
        $this->assertSame([0, 2], [OdooSyncReject::count(), OdooPayment::count()]);
    }
}
