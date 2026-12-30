<?php

namespace Tests\Feature\Platform;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\CompanyFeature;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\TestCase;

/** قسمُ «الشركات» في مركز القدرات: المالكُ يفتح القدرةَ لشركةٍ أو يغلقها، بسببٍ وتأكيدِ هوية. */
class CompanyFeatureScreenTest extends TestCase
{
    private const URL = '/admin/features/' . MirrorScope::FEATURE;
    private Company $a;
    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة ألف']);
        $this->b = Company::create(['name_ar' => 'شركة باء']);
    }

    private function confirmed(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    public function test_the_owner_opens_and_closes_one_company_and_sees_why(): void
    {
        $this->actingAs($this->owner);
        $this->get(self::URL)->assertOk()->assertSee('شركة ألف')->assertSee('شركة باء')->assertSee('لم يُتَّخذ قرار');
        $this->assertFalse(CompanyFeatures::on(MirrorScope::FEATURE, $this->a->id));

        $this->confirmed()->post(self::URL . '/company', ['company_id' => $this->a->id, 'on' => 1, 'reason' => 'تجربةُ شهرٍ واحد'])
            ->assertRedirect(self::URL);
        $this->assertTrue(CompanyFeatures::on(MirrorScope::FEATURE, $this->a->id));
        $this->assertFalse(CompanyFeatures::on(MirrorScope::FEATURE, $this->b->id), 'فُتحت لشركةٍ لم تُختر');
        $this->get(self::URL)->assertSee('تجربةُ شهرٍ واحد')->assertSee($this->owner->name);
        $this->assertSame(1, AuditEntry::where('action', CompanyFeatures::AUDIT_ACTION)->where('record_id', $this->a->id)->count());

        $this->confirmed()->post(self::URL . '/company', ['company_id' => $this->a->id, 'on' => 0, 'reason' => 'انتهت التجربة']);
        $this->assertFalse(CompanyFeatures::on(MirrorScope::FEATURE, $this->a->id));
        $this->assertSame(1, CompanyFeature::count());
    }

    public function test_reason_identity_and_a_real_company_are_required(): void
    {
        $this->actingAs($this->owner);
        $go = ['company_id' => $this->a->id, 'on' => 1, 'reason' => 'سبب'];
        $this->post(self::URL . '/company', $go)->assertRedirectContains('stepup');
        $this->confirmed()->post(self::URL . '/company', ['reason' => '  '] + $go)->assertSessionHasErrors('reason');
        $this->confirmed()->post(self::URL . '/company', ['company_id' => (string) \Illuminate\Support\Str::uuid()] + $go)
            ->assertSessionHasErrors('company_id');
        $this->confirmed()->post('/admin/features/platform.audit_tools/company', $go)->assertNotFound();
        $this->assertSame(0, CompanyFeature::count());
    }

    public function test_nobody_else_sees_or_switches(): void
    {
        foreach ([$this->employee, $this->viewer] as $u) {
            $this->actingAs($u)->get(self::URL)->assertForbidden();
            $this->confirmed()->post(self::URL . '/company', ['company_id' => $this->a->id, 'on' => 1, 'reason' => 'سبب'])->assertForbidden();
        }
        $this->assertSame(0, CompanyFeature::count());
    }

    public function test_the_index_filters_the_per_company_capabilities(): void
    {
        $this->actingAs($this->owner)->get('/admin/features?flag=company')->assertOk()
            ->assertSee('مبيعات أودو المستوردة')->assertDontSee('أدوات التدقيق');
    }
}
