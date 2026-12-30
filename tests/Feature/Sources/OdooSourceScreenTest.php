<?php

namespace Tests\Feature\Sources;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSalesOrder;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\MirrorSync;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** قسمُ استيراد المبيعات في شاشة خوادم أودو: المالكُ وحده يكتشف ويربط ويفعّل ويستورد */
class OdooSourceScreenTest extends TestCase
{
    use FakesOdooServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
    }

    public function test_the_owner_discovers_maps_enables_and_imports(): void
    {
        $c = $this->odooHost('a.example.com', [1 => ['شركة أودو الأولى', 'KWD'], 2 => ['شركة أودو الثانية', 'USD']]);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '777123');
        $hub = Company::create(['name_ar' => 'شركة المنصّة']);
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);

        $this->get(route('integrations.odoo'))->assertOk()->assertSee('اكتشف الشركات')->assertDontSee('استورد الآن');
        $this->post(route('integrations.odoo.discover', $c->id))->assertSessionHasNoErrors();
        $this->assertSame(2, OdooCompany::count());
        $s = OdooCompany::where('odoo_id', 1)->firstOrFail();

        // لا تفعيلَ قبل الربط، ولا بلا سبب
        $on = ['company_id' => $hub->id, 'enabled' => 1, 'reason' => 'تجربة على شركة'];
        $this->post(route('integrations.odoo.feature'), $on)->assertSessionHasErrors('sources');
        $this->post(route('integrations.odoo.map', $s->id), ['company_id' => 'لا-وجود'])->assertSessionHasErrors('sources');
        $this->post(route('integrations.odoo.map', $s->id), ['company_id' => $hub->id])->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.feature'), ['reason' => '  '] + $on)->assertSessionHasErrors();
        $this->assertFalse(CompanyFeatures::on(MirrorScope::FEATURE, $hub->id));
        $this->post(route('integrations.odoo.feature'), $on)->assertSessionHasNoErrors();
        $this->assertTrue(CompanyFeatures::on(MirrorScope::FEATURE, $hub->id));

        $this->post(route('integrations.odoo.sync', $c->id))->assertSessionHasNoErrors();
        $this->assertSame(1, OdooSalesOrder::count());
        $html = $this->get(route('integrations.odoo'))->assertOk()->assertSee('استورد الآن')->assertSee('أوامر البيع')->assertSee('مكتمل')->getContent();
        $this->assertStringNotContainsString('777123', $html, 'الشاشةُ تعرض الحالَ لا المبيعات');

        $audit = AuditEntry::whereIn('action', ['اكتشاف شركات أودو', 'ربط شركة أودو', CompanyFeatures::AUDIT_ACTION, 'استيراد أودو الآن'])->pluck('action')->unique();
        $this->assertCount(4, $audit);

        // إلغاءُ الربط يُخرجها من الأرقام
        $this->post(route('integrations.odoo.map', $s->id), ['company_id' => ''])->assertSessionHasNoErrors();
        $this->assertCount(0, MirrorScope::forCompany($hub->id));
        $this->post(route('integrations.odoo.sync', $c->id))->assertSessionHasErrors('sources');
    }

    public function test_a_failure_is_shown_with_its_reason(): void
    {
        $c = $this->odooHost('a.example.com');
        $this->odooDeny['a.example.com|sale.order'] = "You are not allowed to access 'Sales Order' (sale.order) records.";
        $this->openOdoo($c);
        MirrorSync::run($c, 20);
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertSee('تعثّر')->assertSee('أودو رفض');
    }

    public function test_nobody_but_the_owner_sees_or_maps(): void
    {
        $c = $this->odooHost('a.example.com', [1 => ['شركة أودو السرّية', 'KWD']]);
        $hub = $this->openOdoo($c);
        $s = OdooCompany::sole();
        // دورٌ يملك كلَّ الوحدات ولا يملك المنشأة
        $role = Role::create(['key' => 'all_but_owner', 'name' => 'مدير', 'is_owner' => false, 'is_system' => false,
            'matrix' => array_fill_keys(array_keys((array) config('hub.modules')), ['v' => 1, 'c' => 1, 'e' => 1, 'd' => 1])]);
        $u = User::create(['name' => 'مدير', 'email' => 'm@example.test', 'password' => bcrypt('x'), 'role_id' => $role->id, 'active' => true]);
        $this->assertTrue(hub_can($u, 'companies', 'e'));
        $this->actingAs($u);
        $this->odooCalls = [];
        $this->get(route('integrations.odoo'))->assertForbidden()->assertDontSee('السرّية');
        $this->post(route('integrations.odoo.discover', $c->id))->assertForbidden();
        $this->post(route('integrations.odoo.map', $s->id), ['company_id' => ''])->assertForbidden();
        $this->post(route('integrations.odoo.feature'), ['company_id' => $hub->id, 'enabled' => 0, 'reason' => 'x'])->assertForbidden();
        $this->post(route('integrations.odoo.sync', $c->id))->assertForbidden();
        $this->assertSame([], $this->odooCalls);
        $this->assertSame($hub->id, $s->fresh()->company_id);
        $this->assertTrue(CompanyFeatures::on(MirrorScope::FEATURE, $hub->id));
    }
}
