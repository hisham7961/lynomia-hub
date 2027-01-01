<?php

namespace Tests\Feature\Review32;

use App\Models\Company;
use App\Models\Project;
use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\Task;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Access\Sso\SsoLinks;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ لدفعة الوصول، تتمّتها: سجلٌّ ثانٍ يُكتب من باب الأوّل، وربطان في لحظةٍ واحدة */
class AccessDoorsReviewTest extends TestCase
{
    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    /** @param array<string, array<string, int>> $matrix @param array<string, int> $flags */
    private function person(array $matrix, array $flags = []): User
    {
        $role = Role::create(['name' => 'دور المحاسب', 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'محاسب', 'email' => 'kid@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id, $this->b->id], 'company_reach' => 'listed']);
    }

    /** @param list<string> $ops */
    private function allow(User $u, string $module, array $ops): void
    {
        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $this->a->id, 'module' => $module, 'ops' => $ops, 'starts_at' => now(), 'reason' => 'محاسب الشركة الأولى', 'granted_by' => $this->owner->id]);
    }

    // تقريرُ عملٍ في مشروع شركته يسمّي مهمةً في الأخرى، فتُكتب ساعاتُه عليها: `shiftTaskHours` كتابةٌ جماعيّةٌ لا يراها `CompanyGate`
    public function test_a_report_in_one_company_does_not_write_hours_on_a_task_of_the_other(): void
    {
        $kid = $this->person(['updates' => ['v' => 1], 'tasks' => ['v' => 1], 'projects' => ['v' => 1]]);
        $this->allow($kid, 'updates', ['a', 'e']);
        $mine = Project::create(['name' => 'مشروع النخيل', 'company_id' => $this->a->id]);
        $theirs = Project::create(['name' => 'مشروع الصفصاف', 'company_id' => $this->b->id]);
        $task = Task::create(['title' => 'مهمة الصفصاف', 'project_id' => $theirs->id, 'company_id' => $this->b->id, 'status' => 'جديدة', 'act_h' => 1]);

        $this->actingAs($kid)->post(route('m.store', 'updates'), ['workDate' => now()->toDateString(), 'projectId' => $mine->id, 'taskId' => $task->id, 'done' => 'عمل', 'hours' => 7]);
        $this->assertSame(1.0, (float) $task->fresh()->act_h, 'كُتبت ساعاتٌ على مهمةِ شركةٍ لا يكتب فيها');
    }

    // طلبا ربطٍ في لحظةٍ واحدة يمرّان معاً على «أمربوط هو؟»: فيُدخَل الحسابُ بهويّتين عند المزوّد نفسِه
    public function test_two_links_at_once_leave_one_identity(): void
    {
        foreach (['auth.oidc_on' => '1', 'auth.oidc_issuer' => 'https://id.test.local', 'auth.oidc_client_id' => 'hub', 'auth.oidc_secret' => 's'] as $k => $v) $this->hubSetting($k, $v);
        $u = $this->person(['fin' => ['v' => 1]]);
        $this->actingAs($u);
        $between = true;
        SsoIdentity::creating(function () use (&$between, $u): void {
            if (! $between) return;
            $between = false;
            SsoLinks::link($u, ['subject' => 'second', 'email' => 'b@test.local']);   // الطلبُ الآخر بين السؤال والكتابة
        });
        SsoLinks::link($u, ['subject' => 'first', 'email' => 'a@test.local']);
        $this->assertCount(1, SsoLinks::of($u));
    }
}
