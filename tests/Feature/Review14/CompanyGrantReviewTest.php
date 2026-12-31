<?php

namespace Tests\Feature\Review14;

use App\Models\Company;
use App\Models\Incident;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\CompanyGrants;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ١٤ — الشركةُ بموعد (D-013). كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح */
class CompanyGrantReviewTest extends TestCase
{
    use InteractsWithMobileAuth;

    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    private function person(string $mail, array $flags = [], array $companies = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $all]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies ?: null]);
    }

    public function test_تعديل_هاتف_من_انتهت_منحته_يعطيه_شركات_مدير_المستخدمين_المقيد_على_الدوام(): void
    {
        $manager = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $u = $this->person('dated@test.local');
        $this->assertNull(CompanyGrantDesk::give($this->person('admin@test.local', ['users' => 1]), $u, [$this->b->id], null, now()->addDays(2), 'يغطّي زميلاً في إجازته', true));
        $this->travel(3)->days();
        $this->assertSame([], hub_company_ids($u->fresh()), 'المقدّمة: انتهت منحتُه فلا شركةَ له');

        $this->actingAs($manager)->put(route('users.update', $u), ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id,
            'status' => 'نشط', 'phone' => '55512345'])->assertForbidden();   // لا شركةَ تجمعهما بعد انتهائها
        CompanyGrants::forget();
        $this->assertSame([], (array) $u->fresh()->companies);
        $this->assertSame([], hub_company_ids($u->fresh()), 'حفظُ الهاتف أعطاه شركةَ المدير بلا موعد');
    }

    public function test_من_انتهت_منحته_يقرا_في_قائمة_النموذج_عناوين_حوادث_الشركة_التي_اغلقت_عنه(): void
    {
        $u = $this->person('dated@test.local');
        $this->assertNull(CompanyGrantDesk::give($this->person('admin@test.local', ['users' => 1]), $u, [$this->b->id], null, now()->addDays(2), 'يغطّي زميلاً في إجازته', true));
        $p = Project::create(['name' => 'مشروعُ الصفصاف', 'status' => 'قيد التنفيذ', 'company_id' => $this->b->id]);
        Incident::create(['title' => 'اختراقُ خادم الرواتب', 'severity' => 'حرج', 'status' => 'مفتوح', 'project_id' => $p->id]);
        $this->travel(3)->days();
        $this->actingAs($u);
        CompanyGrants::forget();

        $this->assertFalse(str_contains((string) $this->get(route('m.index', 'incidents'))->assertOk()->getContent(), 'اختراقُ خادم الرواتب'), 'المقدّمة: قائمةُ الحوادث مغلقةٌ عنه');
        $this->assertFalse(str_contains((string) $this->get(route('m.create', 'deploys'))->assertOk()->getContent(), 'اختراقُ خادم الرواتب'),
            'قائمةُ «الحادثة» في نموذج النشر تعرض عناوينَ كلِّ الشركات: ما تُعرف شركتُه من مشروعه لا يُصفّى');
    }

    public function test_جوال_من_انتهت_منحته_لا_يقال_له_ان_يمحو_ما_زامنه_من_الشركة_التي_اغلقت_عنه(): void
    {
        $u = $this->person('dated@test.local');
        $this->assertNull(CompanyGrantDesk::give($this->person('admin@test.local', ['users' => 1]), $u, [$this->b->id], null, now()->addDays(2), 'يغطّي زميلاً في إجازته', true));
        $p = Project::create(['name' => 'مشروعُ الصفصاف', 'status' => 'قيد التنفيذ', 'company_id' => $this->b->id]);
        $sync = function (string $cursor = '') use ($u) {
            CompanyGrants::forget();
            $token = $this->mobileLogin($u, 'inst-dated-sync-01')['access_token'];

            return $this->withHeaders($this->bearer($token))->getJson('/api/mobile/v1/sync/projects?cursor=' . urlencode($cursor))->assertOk()->json('data');
        };
        $before = $sync();
        $this->assertContains($p->id, array_column($before['records'], 'id'), 'المقدّمة: زامنه وهو له');
        $this->travel(3)->days();
        $after = $sync($before['next_cursor']);

        $this->assertTrue(in_array($p->id, array_column($after['tombstones'], 'id'), true) || $after['sync_version'] !== $before['sync_version'],
            'لا شاهدَ حذفٍ ولا نسخةٌ جديدة: يبقى المشروعُ في خبيئة الجهاز ويُعرض بلا اتصال');
    }

    public function test_منحة_تبدا_لاحقا_تحجب_كل_شيء_من_لحظة_حفظها_وتقول_الشاشة_انها_انتهت(): void
    {
        $u = $this->person('dated@test.local');
        $this->assertNull(CompanyGrantDesk::give($this->person('admin@test.local', ['users' => 1]), $u, [$this->b->id], now()->addDays(3), now()->addDays(9), 'يغطّي زميلاً في إجازته', true));
        CompanyGrants::forget();
        $this->assertNull(hub_company_ids($u), 'كان يرى الكلّ، ويبقى كذلك إلى أن تبدأ منحتُه');

        $page = strip_tags((string) $this->actingAs($u)->get(route('portal.me'))->assertOk()->getContent());
        $this->assertFalse(str_contains($page, 'لا شركة في نطاقك الآن'));
        $this->assertFalse(str_contains($page, 'انتهت مدةُ ما مُنح لك'), 'منحتُه تبدأ بعد ثلاثة أيام، والشاشةُ تقول إنها انتهت وتطلب تجديدها');
    }
}
