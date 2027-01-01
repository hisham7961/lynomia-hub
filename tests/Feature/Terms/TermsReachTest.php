<?php

namespace Tests\Feature\Terms;

use App\Models\Client;
use App\Models\Company;
use App\Models\ContractTerm;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyAuthority;
use App\Support\Access\OneCompany;
use App\Support\Law\Terms\TermScope;
use App\Support\Platform\CompanyFeatures;

/** بنودُ العقد بعد قواعد الوصول */
class TermsReachTest extends TermsCase
{
    public function test_من_له_تعديل_العقود_في_شركة_بمنحة_يكتب_بنودها_وحدها(): void
    {
        $b = Company::create(['name_ar' => 'باء']);
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $b->id, true, 'تجربة');
        $far = $this->contract(['company_id' => $b->id, 'client_id' => Client::create(['name' => 'عميل باء', 'company_id' => $b->id])->id]);
        $paper = $this->paper($far, self::TEXT);
        $u = $this->person(['contracts' => ['v' => 1]]);
        $u->forceFill(['companies' => [$this->co->id, $b->id]])->save();
        $this->send($this->first(), $u->fresh())->assertForbidden();

        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->co->id, 'module' => 'contracts', 'ops' => ['e'], 'starts_at' => now(), 'reason' => 'عقود الأولى', 'granted_by' => $this->owner->id]);
        $this->app->forgetInstance(CompanyAuthority::class);
        $u = $u->fresh();
        $this->send($this->first(), $u)->assertSessionHasNoErrors()->assertRedirect();
        $this->send($this->first(['file' => $paper->id]), $u, $far)->assertForbidden();
        $this->assertSame([(string) $this->deal->id], ContractTerm::query()->orderBy('id')->pluck('contract_id')->map('strval')->all());
        $this->assertTrue(TermScope::mayWrite($u, (string) $this->co->id));
        $this->assertFalse(TermScope::mayWrite($u, (string) $b->id));
    }

    public function test_من_لا_يجمع_يفتح_بنود_العقد_بشركة_العقد(): void
    {
        $b = Company::create(['name_ar' => 'باء']);
        $u = $this->person(role: ['flags' => [OneCompany::FLAG => 0]]);
        $u->forceFill(['companies' => [$this->co->id, $b->id]])->save();
        $this->sure($this->first());
        $this->actingAs($u->fresh())->withSession(['hub.company' => $b->id])->get(route('terms.show', $this->deal->id))->assertOk()->assertSee('الدفعة الأولى');
        $H = $this->bearer($this->mobileLogin($u)['access_token']);
        $this->withHeaders($H)->getJson('/api/mobile/v1/ops/contract-terms/' . $this->deal->id)->assertOk();
    }

    public function test_المحصور_بعميل_لا_يبلغ_بنود_عقد_غيره(): void
    {
        $this->sure($this->first());
        $u = $this->person();
        $u->forceFill(['clients' => [Client::create(['name' => 'غيره', 'company_id' => $this->co->id])->id]])->save();
        $this->actingAs($u->fresh())->get(route('terms.show', $this->deal->id))->assertNotFound();
        $this->send($this->first(['due_on' => '2027-03-02']), $u->fresh())->assertNotFound();
        $this->get(route('terms.index'))->assertOk()->assertDontSee('توريدُ الواحة');
    }
}
