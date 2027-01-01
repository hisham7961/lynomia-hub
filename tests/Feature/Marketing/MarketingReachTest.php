<?php

namespace Tests\Feature\Marketing;

use App\Models\Client;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyReach;
use App\Support\Access\OneCompany;

/** من يبلغ الحملاتِ بعد قواعد الوصول: المحصورُ بعملاءَ أو مشاريع، وصاحبُ فعلٍ في شركةٍ واحدة، ومن لا يجمع، ومن لا شركةَ له */
class MarketingReachTest extends MarketingCase
{
    /** من يقرأ الشركتين، ولا يكتب بدوره */
    private function reader(): User
    {
        $u = $this->person(['posts' => ['v' => 1]]);
        $u->forceFill(['companies' => [$this->co->id, $this->other->id]])->save();

        return $u->fresh();
    }

    public function test_من_حصر_بعملاء_أو_مشاريع_لا_يقرأ_حملات_الشركة(): void
    {
        $c = $this->campaign();
        $this->cost($c, '75');
        $few = $this->person();
        $few->forceFill(['clients' => [Client::create(['name' => 'عميل', 'company_id' => $this->co->id])->id]])->save();
        foreach ([$few->fresh(), $this->person(role: ['scope' => 'proj'])] as $u) {
            $this->actingAs($u)->get(route('marketing.index'))->assertForbidden()->assertDontSee('حملة الشتاء');
            $this->get(route('marketing.campaign', $c->id))->assertForbidden();
            $this->send(['do' => 'cost', 'id' => $c->id, 'spent_on' => '2027-03-10', 'amount' => '5', 'note' => 'كشف آخر'], $u)->assertForbidden();
            $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/marketing')->assertForbidden();
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
        }
        $this->assertSame(['75.000'], \App\Models\MarketingCost::query()->where('campaign_id', $c->id)->orderBy('id')->pluck('amount')->map('strval')->all());
    }

    public function test_من_له_التعديل_في_شركة_بمنحة_يكتب_حملاتها_وحدها(): void
    {
        $u = $this->reader();
        $mine = $this->campaign();
        $far = $this->campaign(['company_id' => $this->other->id, 'name' => 'حملة باء']);
        $new = ['do' => 'campaign', 'name' => 'جديدة', 'starts_on' => '2027-03-02', 'currency' => 'KWD'];
        $this->send($new + ['company' => $this->co->id], $u)->assertForbidden();

        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->co->id, 'module' => 'posts', 'ops' => ['e'], 'starts_at' => now(), 'reason' => 'مسوّق الأولى', 'granted_by' => $this->owner->id]);
        $this->refreshApplicationAuthority();
        $this->send($new + ['company' => $this->co->id], $u)->assertSessionHasNoErrors()->assertRedirect();
        $this->send(['do' => 'cost', 'id' => $mine->id, 'spent_on' => '2027-03-10', 'amount' => '5', 'note' => 'كشف الإعلان'], $u)->assertSessionHasNoErrors()->assertRedirect();
        $this->send($new + ['company' => $this->other->id], $u)->assertForbidden();
        $this->send(['do' => 'cost', 'id' => $far->id, 'spent_on' => '2027-03-10', 'amount' => '5', 'note' => 'كشف الإعلان'], $u)->assertForbidden();
        $this->assertSame([0, 1], [MarketingCampaign::query()->where('company_id', $this->other->id)->where('name', 'جديدة')->count(), MarketingCampaign::query()->where('company_id', $this->co->id)->where('name', 'جديدة')->count()]);

        // والزرُّ حيث يُقبل
        $this->get(route('marketing.index', ['company' => $this->co->id]))->assertOk()->assertSee('حملةٌ جديدة');
        $this->get(route('marketing.index', ['company' => $this->other->id]))->assertOk()->assertDontSee('حملةٌ جديدة');
    }

    public function test_من_لا_يجمع_يفتح_الحملة_بشركتها_ومن_لا_شركة_له_لا_يرى(): void
    {
        $c = $this->campaign(['company_id' => $this->other->id, 'name' => 'حملة باء']);
        $u = $this->person(role: ['flags' => [OneCompany::FLAG => 0]]);
        $u->forceFill(['companies' => [$this->co->id, $this->other->id]])->save();
        $this->actingAs($u->fresh())->withSession(['hub.company' => $this->co->id])->get(route('marketing.index'))->assertOk()->assertDontSee('حملة باء');
        $this->get(route('marketing.campaign', $c->id))->assertNotFound();
        $this->get(route('marketing.campaign', ['id' => $c->id, 'company' => $this->other->id]))->assertOk()->assertSee('حملة باء');

        $none = $this->person();
        $none->forceFill(['companies' => [], 'company_reach' => CompanyReach::LISTED])->save();
        $this->actingAs($none->fresh())->get(route('marketing.campaign', $c->id))->assertNotFound();
        $this->get(route('marketing.index'))->assertOk()->assertDontSee('حملة باء');
    }

    private function refreshApplicationAuthority(): void
    {
        $this->app->forgetInstance(\App\Support\Access\CompanyAuthority::class);
    }
}
