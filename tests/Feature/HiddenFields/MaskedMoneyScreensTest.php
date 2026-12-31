<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Approval;
use App\Models\Budget;
use App\Models\ChangeOrder;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\FinDocument;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Documents\ChangeOrderDoc;
use App\Support\Documents\Proposal;
use App\Support\Insights\SupplierScores;
use App\Support\Platform\Modules\FieldMask;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** شاشاتُ المال: المحجوبُ يُقال إنّه محجوب، ولا تُجمَع عملتان، ولا يُحسَب في «فواتيره» ما ليس فاتورة */
class MaskedMoneyScreensTest extends TestCase
{
    use MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    private function invoice(?Client $c, float $total, float $paid, array $more = []): FinDocument
    {
        return FinDocument::create($more + ['doc_no' => 'INV-' . $total, 'kind' => 'فاتورة مبيعات', 'client_id' => $c?->id, 'partner' => $c?->name,
            'total' => $total, 'paid' => $paid, 'currency' => 'د.ك', 'date' => now()->toDateString(), 'state' => 'مرسلة']);
    }

    /* ───────── رحلة العميل ───────── */

    public function test_the_journey_total_counts_live_sales_invoices_only(): void
    {
        $c = Client::create(['name' => 'عميل الحساب']);
        $this->invoice($c, 1000, 400);
        $this->invoice($c, 71, 0, ['state' => 'ملغاة']);
        $this->invoice($c, 72, 0, ['state' => 'مسودة']);
        $this->invoice($c, 400, 400, ['doc_no' => 'PAY-1', 'kind' => 'دفعة واردة', 'state' => 'مدفوعة']);
        $this->invoice($c, 73, 0, ['doc_no' => 'EXP-1', 'kind' => 'مصروف']);

        $r = $this->actingAs($this->owner)->get('/journey/' . $c->id)->assertOk();
        $fin = $r->original->getData()['fin'];
        $this->assertSame(1000.0, $fin['total'], 'الدفعةُ والمصروفُ والملغاةُ والمسودةُ ليست من فواتيره');
        $this->assertSame(400.0, $fin['paid']);
        $this->assertSame(5, $fin['count'], 'والخيطُ يعرض مستنداته كلَّها');
        $r->assertSee('1,000.0')->assertSee('600.0')->assertSee('PAY-1')->assertSee('EXP-1');
    }

    public function test_the_journey_never_adds_two_currencies(): void
    {
        $c = Client::create(['name' => 'عميل العملتين']);
        $this->invoice($c, 1000, 400);
        $this->invoice($c, 300, 100, ['currency' => 'دولار']);
        $this->invoice($c, 50, 0, ['currency' => 'KWD']);   // «د.ك» باسمها الآخر

        $r = $this->actingAs($this->owner)->get('/journey/' . $c->id)->assertOk();
        $money = $r->original->getData()['fin']['money'];
        $this->assertEquals(['total' => 1050.0, 'paid' => 400.0], $money['د.ك']);
        $this->assertEquals(['total' => 300.0, 'paid' => 100.0], $money['دولار']);
        $r->assertDontSee('1,350.0')->assertSee('إجمالي فواتيره، دولار', false)->assertSee('إجمالي فواتيره، د.ك', false);
    }

    public function test_the_journey_total_is_not_cut_by_what_it_lists(): void
    {
        $c = Client::create(['name' => 'عميل كثير الفواتير']);
        for ($i = 0; $i < 104; $i++) $this->invoice($c, 10, 5, ['doc_no' => 'N-' . $i]);
        for ($i = 0; $i < 103; $i++) Quote::create(['doc_no' => 'Q-' . $i, 'title' => 'عرض', 'client_id' => $c->id, 'status' => 'مُرسل', 'total' => 1]);

        $r = $this->actingAs($this->owner)->get('/journey/' . $c->id)->assertOk();
        $this->assertSame(1040.0, $r->original->getData()['fin']['total']);
        $this->assertSame(103, $r->original->getData()['counts']['quotes']);
        $r->assertSee('أحدثَ 100 من كلِّ صنف', false);
    }

    public function test_the_journey_says_masked_instead_of_zero(): void
    {
        $c = Client::create(['name' => 'عميل محجوب', 'value' => 77123, 'prob' => 63, 'vip' => true, 'stage' => 'تفاوض']);
        $this->invoice($c, 48123.5, 12321.5);

        $see = fn (array $hide) => $this->actingAs($this->reader($hide))->get('/journey/' . $c->id)->assertOk();

        $r = $see(['fin' => ['total', 'paid'], 'clients' => ['value', 'prob', 'vip', 'stage']]);
        $r->assertSee(FieldMask::TEXT)->assertSee('عميل محجوب');
        foreach (['48,123.5', '12,321.5', '35,802.0', '77,123', '63٪', '26٪', 'عميل VIP', 'تفاوض'] as $leak) $r->assertDontSee($leak);
        $r->assertDontSee('<b>0.0</b>', false);

        // حُجب المدفوعُ وحدَه: الإجماليُّ يظهر، والمتبقّي والنسبةُ يكشفانه فلا يظهران
        $r = $see(['fin' => ['paid']]);
        $r->assertSee('48,123.5')->assertDontSee('12,321.5')->assertDontSee('35,802.0')->assertDontSee('غير محصّل')->assertSee(FieldMask::TEXT);

        // حُجبت صلةُ المستند بالعميل: لا مستنداتِ في رحلته، ولا «صفر»
        $r = $see(['fin' => ['clientId', 'partner']]);
        $r->assertDontSee('INV-48123.5')->assertDontSee('48,123.5')->assertSee(FieldMask::TEXT)->assertDontSee('<b>0.0</b>', false);

        // ومن يملك الحقَّ يرى ما كان يراه
        $r = $see([]);
        foreach (['48,123.5', '12,321.5', '35,802.0', '77,123', 'إغلاق 63٪', 'عميل VIP'] as $v) $r->assertSee($v);
        $r->assertDontSee(FieldMask::TEXT);
    }

    /* ───────── الموردون والمشتريات ───────── */

    public function test_supplier_scores_follow_the_reader_and_never_add_two_currencies(): void
    {
        [$a, $b] = [Company::create(['name_ar' => 'أ']), Company::create(['name_ar' => 'ب'])];
        $s1 = Supplier::create(['name' => 'مورد أول', 'company_id' => $a->id]);
        $s2 = Supplier::create(['name' => 'مورد ثانٍ', 'company_id' => $b->id]);
        $buy = fn ($s, $co, $amount, $cur) => Purchase::create(['doc_no' => 'PO-' . $amount, 'supplier_id' => $s->id, 'company_id' => $co->id, 'amount' => $amount, 'currency' => $cur, 'status' => 'مستلم', 'date' => now()->toDateString()]);
        $buy($s1, $a, 711003, 'د.ك');
        $buy($s1, $a, 122007, 'دولار');
        $buy($s2, $b, 533009, 'د.ك');

        $html = $this->seenBy($this->owner, '/supplier-scores');
        $this->assertShows($html, ['833,010', '1,366,019'], ['711,003.0 د.ك', '122,007.0 دولار', '533,009.0'], 'عملتان بلا سعر:');

        // المالكُ ملأ الخبيئةَ للتوّ: المحجوبُ عنه لا يقرؤها
        $this->actingAs($this->owner)->get('/supplier-scores');
        $html = self::withoutOpaqueIds((string) $this->actingAs($this->reader(['purchases' => ['amount']]))->get('/supplier-scores')->assertOk()->getContent());
        $this->assertShows($html, ['711,003', '122,007', '533,009', '1,244,012', 'أنفقنا معهم <b>0'], [FieldMask::TEXT, 'مورد أول'], 'مبلغٌ محجوب:');

        // بلا صلاحية المشتريات لا رقمَ منها، والسببُ مقول
        $html = $this->seenBy($this->reader([], [], ['matrix' => ['purchases' => ['v' => 0]]]), '/supplier-scores');
        $this->assertShows($html, ['711,003', '533,009', 'أنفقنا معهم'], ['ليست رؤيتُه من صلاحيات دورك', 'مورد ثانٍ'], 'بلا صلاحية:');

        // والمعزولُ على شركةٍ لا يرى موردَ غيرها ولا إنفاقَه
        $this->actingAs($this->reader([], [], ['companies' => [$a->id]]));
        $this->assertSame(['مورد أول'], array_column(SupplierScores::all(true)['rows'], 'name'));
    }

    public function test_printed_documents_say_masked_and_the_customer_copy_stays_complete(): void
    {
        $sup = Supplier::create(['name' => 'مورد الطباعة', 'phone' => '55512345', 'email' => 'sup@x.test']);
        $po = Purchase::create(['doc_no' => 'PO-1', 'supplier_id' => $sup->id, 'amount' => 622013, 'items' => 'طابعات عددها 311', 'currency' => 'د.ك', 'status' => 'معتمد']);
        $c = Client::create(['name' => 'عميل العرض', 'phone' => '55598765']);
        $q = Quote::create(['doc_no' => 'Q-1', 'title' => 'عرض', 'client_id' => $c->id, 'status' => 'مُرسل', 'items' => 'تطوير | 1 | 844021', 'amount' => 844021, 'total' => 844021, 'cost' => 233017, 'currency' => 'د.ك']);
        $co = ChangeOrder::create(['doc_no' => 'CO-1', 'title' => 'توسعة', 'status' => 'مسودة', 'value_delta' => 355019, 'timeline_days' => 27, 'currency' => 'د.ك', 'reason' => 'طلب إضافي']);

        $u = $this->reader(['purchases' => ['amount', 'items'], 'suppliers' => ['phone', 'email'], 'quotes' => ['total', 'amount', 'items'], 'clients' => ['phone'], 'changeorders' => ['valueDelta', 'timelineDays']]);
        $this->assertShows($this->seenBy($u, "/purchase/{$po->id}/doc"), ['622,013', '311', '55512345', 'sup@x.test'], [FieldMask::TEXT, 'PO-1', 'مورد الطباعة']);
        $this->assertShows($this->seenBy($u, "/quote/{$q->id}/doc"), ['844,021', '844021', '55598765'], [FieldMask::TEXT, 'Q-1']);
        $this->assertShows(Proposal::html($q, masked: true), ['844,021'], [FieldMask::TEXT], 'الـPDF للقارئ:');
        $this->assertShows(ChangeOrderDoc::html($co), ['355,019', '27 يوماً', 'لا تغيير'], [FieldMask::TEXT, 'طلب إضافي']);
        // ما يُرسَل للعميل ويُؤرشَف ليس بعين الموظّف الذي ضغط الزرّ
        $this->assertShows(Proposal::html($q), [FieldMask::TEXT, '233,017'], ['844,021'], 'نسخةُ العميل:');

        $this->assertShows($this->seenBy($this->owner, "/purchase/{$po->id}/doc"), [FieldMask::TEXT], ['622,013', '55512345']);
    }

    /* ───────── العروض والمبيعات ───────── */

    public function test_a_quote_comparison_names_what_it_does_not_compare(): void
    {
        $q = Quote::create(['doc_no' => 'Q-2', 'title' => 'عرض', 'status' => 'مسودة', 'total' => 411023, 'cost' => 122029, 'currency' => 'د.ك']);
        $q->update(['total' => 455029, 'title' => 'عرض معدّل']);

        $html = $this->seenBy($this->reader(['quotes' => ['total']]), "/quote/{$q->id}/diff");
        $this->assertShows($html, ['411023', '455029', '411,023'], ['عرض معدّل', 'لا تُقارَن هنا حقولٌ محجوبة', 'الإجمالي', 'MRR']);
        $this->assertShows($this->seenBy($this->owner, "/quote/{$q->id}/diff"), ['محجوبة عن دورك'], ['455029']);
    }

    public function test_the_sales_board_distinguishes_masked_from_not_measured(): void
    {
        Quote::create(['doc_no' => 'Q-3', 'title' => 'أول', 'status' => 'مقبول', 'total' => 711031, 'cost' => 355517, 'discount' => 71101, 'currency' => 'د.ك', 'owner_id' => $this->employee->id]);
        Client::create(['name' => 'فرصة', 'stage' => 'تفاوض', 'value' => 622037, 'prob' => 50]);
        $say = fn (array $hide) => $this->seenBy($this->reader($hide, ['finAnalytics']), '/sales');

        $this->assertShows($say([]), [FieldMask::TEXT], ['711,031.000', '622,037.000', '311,018.500', '50٪']);
        $this->assertShows($say(['quotes' => ['cost'], 'clients' => ['prob']]), ['311,018', '50٪'], ['711,031.000', '622,037.000', FieldMask::TEXT], 'الهامشُ والمرجَّح:');
        $this->assertShows($say(['quotes' => ['total'], 'clients' => ['value']]), ['711,031', '622,037', '>0.000'], [FieldMask::TEXT, 'مقبولة'], 'القيم:');
        $this->assertShows($say(['quotes' => ['status'], 'clients' => ['stage']]), ['711,031', '622,037', 'لا خسائر'], ['حالاتُ العروض محجوبة عن دورك', 'مراحلُ العملاء محجوبة عن دورك'], 'الحالات:');
    }

    /* ───────── القوائم والواجهات ───────── */

    /** «?status=» و«?overdue=1» و«?qc=» تُجيب عمّا حُجب ولو لم يُطبع: من يرشّح بها يقرؤها بالقائمة */
    public function test_a_hidden_status_cannot_be_read_through_a_filter(): void
    {
        $this->invoice(Client::create(['name' => 'أ']), 100, 0, ['doc_no' => 'INV-PAID', 'state' => 'مدفوعة', 'due' => now()->subDays(9)->toDateString()]);
        $this->invoice(Client::create(['name' => 'ب']), 200, 0, ['doc_no' => 'INV-SENT', 'state' => 'مرسلة', 'due' => now()->subDays(9)->toDateString()]);
        $paid = rawurlencode('مدفوعة');

        $u = $this->reader(['fin' => ['state']], ['exp']);
        foreach (["/m/fin?status=$paid", '/m/fin?overdue=1', "/m/fin/export?status=$paid"] as $url) $this->assertShows($this->seenBy($u, $url), [], ['INV-PAID', 'INV-SENT'], $url);
        $api = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        auth()->forgetGuards();
        $this->assertCount(2, $this->getJson("/api/v1/fin?status=$paid", $api)->assertOk()->json('data'));
        $this->assertShows($this->seenBy($u, '/m/fin'), ['تجاوز تاريخَ استحقاقه'], [], 'واللافتةُ عددٌ مشتقٌّ من الحالة:');
        $this->actingAs($u)->get('/m/fin/board')->assertForbidden();

        // ومن يراها تعمل له كما كانت
        $this->assertShows($this->seenBy($this->owner, "/m/fin?status=$paid"), ['INV-SENT'], ['INV-PAID']);
        $this->assertShows($this->seenBy($this->owner, '/m/fin?overdue=1'), ['INV-PAID'], ['INV-SENT']);
        $this->assertShows($this->seenBy($this->owner, '/m/fin'), [], ['تجاوز تاريخَ استحقاقه']);
    }

    /** والمرشِّحُ بعمود الربط نفسِه، وفحصُ الجودة المبنيُّ على حقلين: القائمةُ تقول المحجوبَ منهما */
    public function test_a_hidden_link_or_kind_cannot_be_read_through_a_filter(): void
    {
        [$mine, $other] = [Company::create(['name_ar' => 'الأولى']), Company::create(['name_ar' => 'الثانية'])];
        $this->invoice(null, 100, 0, ['doc_no' => 'INV-MINE', 'company_id' => $mine->id]);
        $this->invoice(null, 200, 0, ['doc_no' => 'TR-OTHER', 'company_id' => $other->id, 'kind' => 'تحويل']);
        $company = '/m/fin?f[company_id]=' . $mine->id;
        $this->assertShows($this->seenBy($this->reader(['fin' => ['companyId']]), $company), [], ['INV-MINE', 'TR-OTHER'], 'بالشركة المحجوبة:');
        $this->assertShows($this->seenBy($this->reader(['fin' => ['kind']]), '/m/fin?qc=partner'), [], ['INV-MINE', 'TR-OTHER'], 'بالنوع المحجوب:');

        foreach ([$company, '/m/fin?qc=partner'] as $url) $this->assertShows($this->seenBy($this->reader(), $url), ['TR-OTHER'], ['INV-MINE'], 'ومن يراهما:');
    }

    public function test_board_columns_total_each_currency_alone(): void
    {
        Contract::create(['type' => 'عقد عميل', 'title' => 'عقد أ', 'status' => 'ساري', 'value' => 311041, 'currency' => 'د.ك']);
        Contract::create(['type' => 'عقد عميل', 'title' => 'عقد ب', 'status' => 'ساري', 'value' => 122043, 'currency' => 'دولار']);

        $this->assertShows($this->seenBy($this->owner, '/m/contracts/board'), ['433,084'], ['311,041', '122,043']);
        $this->assertShows($this->seenBy($this->reader(['contracts' => ['value']]), '/m/contracts/board'), ['311,041', '122,043'], ['عقد أ']);
    }

    public function test_the_metric_series_of_a_hidden_field_is_not_served(): void
    {
        $s = \App\Models\SocialAccount::create(['name' => 'حساب', 'handle' => '@x', 'platform' => 'انستغرام', 'followers' => 711047]);
        \App\Support\Ops\Metrics::capture('social', $s, 'manual');
        $get = function (User $u) use ($s) {
            auth()->forgetGuards();

            return (string) $this->getJson("/api/v1/metrics/social/{$s->id}?metric=followers", ['Authorization' => 'Bearer ' . $this->apiToken($u)])->getContent();
        };
        $this->assertStringContainsString('711047', $get($this->owner));
        $this->assertStringNotContainsString('711047', $get($this->reader(['social' => ['followers']])));
    }

    /* ───────── الموافقة ───────── */

    public function test_nobody_approves_an_amount_blindly_without_being_told(): void
    {
        $u = $this->reader(['approvals' => ['amount', 'currency']], ['approve']);
        $a = Approval::create(['title' => 'شراء خادم', 'type' => 'مالية', 'amount' => 822049, 'currency' => 'د.ك', 'status' => 'معلّق', 'approver_id' => $u->id]);

        $this->assertShows($this->seenBy($u, "/m/approvals/{$a->id}"), ['822,049', '822049'], [FieldMask::TEXT, 'شراء خادم']);
        $a->update(['approver_id' => $this->owner->id]);
        $this->assertShows($this->seenBy($this->owner, "/m/approvals/{$a->id}"), [FieldMask::TEXT], ['822,049']);
    }

    /* ───────── نصُّ العقد من قالبه ───────── */

    public function test_a_contract_template_is_not_filled_with_what_its_writer_cannot_see(): void
    {
        $c = Client::create(['name' => 'عميل العقد', 'phone' => '+96555512377']);
        $ct = Contract::create(['type' => 'عقد عميل', 'title' => 'عقد', 'status' => 'مسودة', 'client_id' => $c->id, 'value' => 644071, 'currency' => 'د.ك']);
        $tpl = \App\Models\SignTemplate::create(['name' => 'قالب', 'body' => 'قيمة العقد {المبلغ} مع {اسم_الطرف_الثاني}، هاتفه {هاتف_الطرف_الثاني}']);
        $data = ['template_id' => $tpl->id, 'contract_id' => $ct->id, 'title' => 'طلب', 'pass' => '4321'];
        $u = $this->reader(['contracts' => ['value'], 'clients' => ['phone']]);

        $this->actingAs($this->owner)->post(route('esign.preview'), $data)->assertOk()->assertSee('644,071')->assertSee('+96555512377');
        $seen = (string) $this->actingAs($u)->post(route('esign.preview'), $data)->assertOk()->getContent();
        $this->assertShows($seen, ['644,071', '55512377'], ['قيمة العقد ⟦محجوب عن دورك⟧', 'عميل العقد']);

        // والطلبُ وثيقةٌ يقرؤها منشئها: لا تُملأ له بالمحجوب، ويُنشئها إن كتب القيمة أو رآها
        $this->actingAs($u)->post(route('esign.store'), $data)->assertSessionHas('err', fn ($m) => str_contains($m, 'قيمة العقد') && str_contains($m, 'محجوب عن دورك'));
        $this->assertSame(0, \App\Models\SignRequest::count());
        $this->actingAs($u)->post(route('esign.store'), $data + ['vars' => ['المبلغ' => '5', 'هاتف_الطرف_الثاني' => '6']])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('esign.store'), $data)->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['قيمة العقد 5 مع عميل العقد، هاتفه 6', 'قيمة العقد 644,071.000 مع عميل العقد، هاتفه +96555512377'], \App\Models\SignRequest::pluck('body')->all());
    }

    /* ───────── بطاقاتُ السجلّات ───────── */

    /** بطاقةُ السجلّ الخاصّة: المشتقُّ من محجوبٍ يُحجب معه، وما بقي ظاهرٌ يبقى */
    public function test_record_cards_hide_what_is_derived(): void
    {
        $c = Client::create(['name' => 'عميل البطاقة', 'value' => 511053, 'prob' => 60, 'stage' => 'تفاوض']);
        $this->invoice($c, 322057, 0);
        $p = Project::create(['name' => 'مشروع البطاقة', 'status' => 'قيد التنفيذ', 'client_id' => $c->id, 'budget' => 733061, 'cost' => 244067, 'currency' => 'د.ك']);
        $ct = Contract::create(['type' => 'عقد عميل', 'title' => 'عقد البطاقة', 'status' => 'ساري', 'client_id' => $c->id, 'value' => 644071, 'currency' => 'د.ك', 'date_start' => now()->subDays(100)->toDateString(), 'date_end' => now()->addDays(17)->toDateString()]);
        $b = Budget::create(['name' => 'ميزانية البطاقة', 'scope' => 'شركة', 'cat' => 'تشغيل', 'amount' => 155073, 'alert_pct' => 80, 'currency' => 'د.ك', 'status' => 'نشطة', 'date_from' => now()->startOfYear()->toDateString(), 'date_to' => now()->endOfYear()->toDateString()]);
        $sv = Service::create(['name' => 'خدمة البطاقة', 'price' => 866079, 'cost' => 277083, 'currency' => 'د.ك', 'cycle' => 'شهري', 'status' => 'نشطة']);

        $T = FieldMask::TEXT;
        foreach ([
            ["/m/clients/{$c->id}", ['clients' => ['value']], ['511,053', '306,631'], []],
            ["/m/clients/{$c->id}", ['fin' => ['state']], [], [$T]],
            ["/m/projects/{$p->id}", ['projects' => ['cost']], ['244,067', '488,994'], []],
            ["/m/contracts/{$ct->id}", ['contracts' => ['value', 'end']], ['644,071', now()->addDays(17)->toDateString(), '17 يوم'], []],
            ["/m/budgets/{$b->id}", ['budgets' => ['amount']], ['155,073'], [$T]],
            ["/m/services/{$sv->id}", ['services' => ['price']], ['866,079', '588,996'], [$T]],
        ] as [$url, $hide, $gone, $there]) {
            $this->assertShows($this->seenBy($this->reader($hide), $url), $gone, $there, $url . ' ' . json_encode($hide));
            $this->assertShows($this->seenBy($this->owner, $url), [$T], array_slice($gone, 0, 1), "$url للمالك");
        }
    }
}
