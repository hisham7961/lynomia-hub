<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Competitor;
use App\Models\Idea;
use App\Models\Incident;
use App\Models\InternalRequest;
use App\Models\PricingPlan;
use App\Models\Project;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * ما لا عمودَ شركةٍ له تُعرف شركتُه من أبيه (`hub_tenancy.via`): الحادثةُ والفكرةُ والطلبُ من المشروع، والمنافسُ
 * وخطّةُ السعر من الخدمة. قائمتُه المستقلّة كانت مغلقةً على المقيَّد، وقائمتُه المنسدلة في نموذجٍ آخر
 * و`GET ops/options/{ref}` في الجوال كانتا تعرضان عناوينَ الشركات كلِّها.
 */
class ParentOwnedOptionsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private User $u;

    /** المرجع ⟵ النموذجُ الذي يعرض قائمتَه */
    private const FORMS = ['incidents' => 'deploys', 'requests' => 'feats', 'ideas' => 'services', 'competitors' => 'services', 'plans' => 'contracts'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $role = Role::create(['name' => 'مقيَّدٌ بشركة', 'scope' => 'all', 'matrix' => $all]);
        $mine = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $other = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        $this->u = User::create(['name' => 'مقيَّد', 'email' => 'bound@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$mine->id]]);

        foreach (['لنا' => $mine->id, 'لغيرنا' => $other->id, 'بلا أب' => null] as $whose => $cid) {
            $p = $cid ? Project::create(['name' => "مشروع {$whose}", 'status' => 'قيد التنفيذ', 'company_id' => $cid])->id : null;
            $s = $cid ? Service::create(['name' => "خدمة {$whose}", 'status' => 'نشطة', 'company_id' => $cid])->id : null;
            Incident::create(['title' => "incidents {$whose}", 'severity' => 'حرج', 'status' => 'مفتوح', 'project_id' => $p]);
            InternalRequest::create(['title' => "requests {$whose}", 'description' => 'وصف', 'status' => 'جديد', 'project_id' => $p]);
            Idea::create(['title' => "ideas {$whose}", 'status' => 'جديدة', 'project_id' => $p]);
            Competitor::create(['name' => "competitors {$whose}", 'status' => 'نشط', 'service_id' => $s]);
            PricingPlan::create(['name' => "plans {$whose}", 'price' => 10, 'status' => 'نشطة', 'service_id' => $s]);
        }
    }

    public function test_every_parent_owned_reference_is_covered_here(): void
    {
        $asked = collect(hub_modules())->flatMap(fn ($m) => collect($m['fields'] ?? [])->pluck('ref'))->filter()->unique();
        $via = array_values(array_filter(array_keys((array) config('hub_tenancy.via')), fn ($k) => $asked->contains($k) && ! hub_company_col($k)));
        $this->assertEqualsCanonicalizing($via, array_keys(self::FORMS), 'مرجعٌ جديدٌ تُعرف شركتُه من أبيه: أضف نموذجَه هنا');
    }

    public function test_web_form_lists_show_only_the_readers_companies(): void
    {
        $this->actingAs($this->u);
        foreach (self::FORMS as $ref => $form) {
            $page = (string) $this->get(route('m.create', $form))->assertOk()->getContent();
            // `str_contains` لا `assertString…`: رسالةُ السقوط لا تطبع الصفحةَ كلَّها
            $this->assertTrue(str_contains($page, "{$ref} لنا"), $ref);
            $this->assertTrue(str_contains($page, "{$ref} بلا أب"), "{$ref}: ما لا أبَ له لا يملكه أحدٌ فيبقى مقروءاً");
            $this->assertFalse(str_contains($page, "{$ref} لغيرنا"), "نموذجُ {$form} يسمّي {$ref} شركةٍ أخرى");
        }
    }

    public function test_mobile_options_show_only_the_readers_companies(): void
    {
        $h = $this->bearer($this->mobileLogin($this->u)['access_token']);
        foreach (array_keys(self::FORMS) as $ref) {
            $names = collect($this->withHeaders($h)->getJson("/api/mobile/v1/ops/options/{$ref}")->assertOk()->json('data.items'))->pluck('name')->sort()->values()->all();
            $this->assertEqualsCanonicalizing(["{$ref} لنا", "{$ref} بلا أب"], $names, $ref);
        }
    }

    public function test_who_is_not_limited_still_sees_all(): void
    {
        foreach (array_keys(self::FORMS) as $ref) $this->assertCount(3, hub_ref_options_scoped($ref, null, $this->owner), $ref);
    }
}
