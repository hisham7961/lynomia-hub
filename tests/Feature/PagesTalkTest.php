<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\HubNotification;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Collaboration\NotificationInbox;
use Tests\TestCase;

/** صفحاتُ التواصل بتكوينها الجديد: مركزُ الأولويات لا يُظهر لقارئه إلا ما له وما يراه اليوم. */
class PagesTalkTest extends TestCase
{
    private function user(string $email, array $matrix = [], array $flags = []): User
    {
        $role = Role::create(['name' => 'دور ' . $email, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'قارئ', 'email' => $email, 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function note(User $u, string $kind, string $text, ?string $module = null, ?string $rec = null, bool $read = false): HubNotification
    {
        return HubNotification::create(['user_id' => $u->id, 'kind' => $kind, 'text' => $text,
            'module' => $module, 'record_id' => $rec, 'read' => $read, 'created_at' => now()]);
    }

    public function test_lanes_partition_every_own_notification_and_nobody_elses(): void
    {
        $this->seedCore();
        $u = $this->user('lanes@test.local');
        foreach (['approval', 'mention', 'sla', 'rule:late', 'auditor-x', 'kpi', 'approval'] as $i => $k) {
            $this->note($u, $k, 'نصّ ' . $i, null, null, $i === 6);
        }
        $this->note($this->owner, 'approval', 'لغيره');

        $c = NotificationInbox::counts((string) $u->id);
        $this->assertSame(['all' => 2, 'new' => 1], $c['decide']);
        $this->assertSame(['all' => 1, 'new' => 1], $c['me']);
        $this->assertSame(['all' => 3, 'new' => 3], $c['alert']);
        $this->assertSame(['all' => 1, 'new' => 1], $c['info']);
        foreach (array_keys(NotificationInbox::LANES) as $lane) {
            $rows = NotificationInbox::query((string) $u->id, $lane)->get();
            $this->assertCount($c[$lane]['all'], $rows, $lane);
            foreach ($rows as $n) {
                $this->assertSame((string) $u->id, (string) $n->user_id);
                $this->assertSame($lane, NotificationInbox::lane($n));
            }
        }
    }

    public function test_detail_pane_never_opens_another_users_notification(): void
    {
        $this->seedCore();
        $u = $this->user('own@test.local');
        $this->note($u, 'mention', 'إشعاري أنا');
        $alien = $this->note($this->owner, 'mention', 'سرٌّ للمالك وحده');

        $this->actingAs($u)->get(route('notifications.index', ['n' => $alien->id]))
            ->assertOk()->assertSee('إشعاري أنا')->assertDontSee('سرٌّ للمالك وحده');
    }

    public function test_record_behind_a_notification_needs_view_today(): void
    {
        $this->seedCore();
        $p = Project::create(['name' => 'مشروع محجوب الاسم', 'status' => 'نشط']);
        $blind = $this->user('blind@test.local');
        $sees = $this->user('sees@test.local', ['projects' => ['v' => 1]]);
        $a = $this->note($blind, 'task', 'مهمة', 'projects', (string) $p->id);
        $b = $this->note($sees, 'task', 'مهمة', 'projects', (string) $p->id);

        $this->assertNull(NotificationInbox::record($a, $blind));
        $this->assertNotNull(NotificationInbox::record($b, $sees));
        $this->actingAs($blind)->get(route('notifications.index', ['n' => $a->id]))
            ->assertOk()->assertDontSee('مشروع محجوب الاسم');
        $this->actingAs($sees)->get(route('notifications.index', ['n' => $b->id]))
            ->assertOk()->assertSee('مشروع محجوب الاسم');
    }

    public function test_hidden_field_stays_hidden_in_the_detail_pane(): void
    {
        $this->seedCore();
        $p = Project::create(['name' => 'مشروع بميزانية', 'status' => 'نشط', 'budget' => 7654321]);
        $u = $this->user('mask@test.local', ['projects' => ['v' => 1]]);
        $u->role->update(['field_rules' => ['projects' => ['budget' => 'hide']]]);
        $n = $this->note($u, 'task', 'مهمة', 'projects', (string) $p->id);

        $html = $this->actingAs($u->fresh())->get(route('notifications.index', ['n' => $n->id]))->assertOk()->getContent();
        $this->assertStringContainsString('مشروع بميزانية', $html);
        $this->assertMaskedValueAbsent($html, '7654321');
        $this->assertMaskedValueAbsent($html, '7,654,321');
    }

    public function test_decision_buttons_only_for_an_approver(): void
    {
        $this->seedCore();
        $ap = Approval::create(['title' => 'طلب شراء', 'type' => 'شراء', 'status' => 'معلّق', 'requested_by' => $this->owner->id]);
        $viewer = $this->user('viewer@test.local', ['approvals' => ['v' => 1]]);
        $n = $this->note($viewer, 'approval', 'طلب ينتظر', 'approvals', (string) $ap->id);
        $o = $this->note($this->owner, 'approval', 'طلب ينتظر', 'approvals', (string) $ap->id);
        $url = route('approvals.approve', $ap->id);

        $this->actingAs($viewer)->get(route('notifications.index', ['n' => $n->id]))->assertOk()->assertDontSee($url, false);
        $this->actingAs($this->owner)->get(route('notifications.index', ['n' => $o->id]))->assertOk()->assertSee($url, false);
    }

    /** تنبيهٌ مفتوحٌ بلا أيقونةٍ ولا فعل كان يُسقط مركز التوصيات كلَّه (500) */
    public function test_recommendations_survive_an_open_alert_instance(): void
    {
        $this->seedCore();
        \Illuminate\Support\Facades\DB::table('alert_instances')->insert([
            'dedup_key' => 'alert:r', 'title' => 'تنبيهٌ مفتوح', 'severity' => 'high', 'status' => 'open',
            'count' => 1, 'first_at' => now(), 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->owner)->get('/recommendations')->assertOk()->assertSee('تنبيهٌ مفتوح');
    }
}
