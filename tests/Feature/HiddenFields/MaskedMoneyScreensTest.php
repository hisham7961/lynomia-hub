<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Client;
use App\Models\FinDocument;
use App\Models\Quote;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\Modules\FieldMask;
use Tests\TestCase;

/** شاشاتُ المال: المحجوبُ يُقال إنّه محجوب، ولا تُجمَع عملتان، ولا يُحسَب في «فواتيره» ما ليس فاتورة */
class MaskedMoneyScreensTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    /** قارئٌ يرى كلَّ الوحدات وحُجبت عنه هذه الحقول @param array<string, list<string>> $hide */
    private function reader(array $hide, array $flags = []): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 0];
        $role = Role::create(['name' => 'قارئ', 'scope' => 'all', 'flags' => $flags,
            'matrix' => collect(array_keys(hub_modules()))->mapWithKeys(fn ($m) => [$m => $all + ['fieldsec' => 1]])->all(),
            'field_rules' => array_map(fn ($keys) => array_fill_keys($keys, 'hide'), $hide)]);

        return User::create(['name' => 'قارئ', 'email' => uniqid() . '@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function invoice(Client $c, float $total, float $paid, array $more = []): FinDocument
    {
        return FinDocument::create($more + ['doc_no' => 'INV-' . $total, 'kind' => 'فاتورة مبيعات', 'client_id' => $c->id, 'partner' => $c->name,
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
}
