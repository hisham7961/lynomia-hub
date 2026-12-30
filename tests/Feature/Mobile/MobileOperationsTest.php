<?php

namespace Tests\Feature\Mobile;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** **مراكزُ التشغيل على الجوال** (`ops/*`): بوّابةُ كلِّ قسمٍ كنظيره الويبيّ، والعزلُ، والفعلُ بأثره وتصعيده */
class MobileOperationsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/ops/';

    private function h(User $u): array
    {
        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    private function user(string $n, array $matrix = [], array $flags = [], array $more = []): User
    {
        $role = Role::create(['name' => $n, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create($more + ['name' => $n, 'email' => $n . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function flow(): Flow
    {
        return Flow::create(['name' => 'مسارُ الفحص', 'module' => 'tasks', 'event' => 'created', 'enabled' => true,
            'cond_field' => 'priority', 'cond_op' => 'eq', 'cond_value' => 'عاجلة',
            'actions' => [['type' => 'notify', 'text' => 'مهمةٌ جديدة']]]);
    }

    public function test_every_centre_keeps_its_web_gate_and_overview_declares_only_what_opens(): void
    {
        $this->seedCore();
        $f = $this->flow();
        $h = $this->withHeaders($this->h($this->user('member', ['tasks' => ['v' => 1]])));

        foreach (['flows', "flows/{$f->id}", 'integrations', 'security', 'kpis', 'team'] as $p) {
            $h->getJson(self::B . $p)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        }
        $h->putJson(self::B . "flows/{$f->id}", ['enabled' => false])->assertStatus(403);
        $h->putJson(self::B . 'security/freeze/exports', ['on' => true])->assertStatus(403);
        $h->deleteJson(self::B . 'security/sessions/x')->assertStatus(403);
        $this->assertTrue($f->fresh()->enabled);

        $a = $h->getJson(self::B . 'overview')->assertOk()->assertJsonPath('data.automation', null)->json('data.access');
        foreach (['flows', 'integrations', 'security', 'kpis', 'team'] as $k) $this->assertFalse($a[$k], $k);
        $this->assertTrue($a['activity']);
    }

    public function test_opsanalytics_flag_opens_kpis_only(): void
    {
        $this->seedCore();
        $h = $this->withHeaders($this->h($this->user('analyst', [], ['opsAnalytics' => 1])));
        $h->getJson(self::B . 'kpis')->assertOk()->assertJsonStructure(['data' => ['summary', 'items']]);
        $h->getJson(self::B . 'flows')->assertStatus(403);
    }

    public function test_overview_and_activity_respect_module_and_company_scope(): void
    {
        $this->seedCore();
        $a = Company::create(['name_ar' => 'ألف', 'status' => 'نشطة']);
        $b = Company::create(['name_ar' => 'باء', 'status' => 'نشطة']);
        foreach ([[$a, 'أثرُ-ألف', 'clients'], [$b, 'أثرُ-باء', 'clients'], [$a, 'أثرُ-راتب', 'payroll']] as [$c, $n, $m]) {
            DB::table('audits')->insert(['action' => 'إضافة', 'module' => $m, 'name' => $n, 'company_id' => $c->id,
                'user_id' => $this->owner->id, 'created_at' => now()]);
        }
        $u = $this->user('iso', ['clients' => ['v' => 1]], [], ['companies' => [$a->id]]);
        $res = $this->withHeaders($this->h($u))->getJson(self::B . 'activity')->assertOk();
        $names = collect($res->json('data.items'))->pluck('name')->all();
        $this->assertContains('أثرُ-ألف', $names);
        $this->assertNotContains('أثرُ-باء', $names, 'نشاطُ شركةٍ أخرى تسرّب');
        $this->assertNotContains('أثرُ-راتب', $names, 'نشاطُ وحدةٍ لا يراها تسرّب');

        $counts = collect($this->getJson(self::B . 'overview')->assertOk()->json('data.counts'))->pluck('module')->all();
        $this->assertSame(['clients'], $counts);
    }

    public function test_activity_pages_by_descending_cursor_without_overlap(): void
    {
        $this->seedCore();
        for ($i = 0; $i < 35; $i++) DB::table('audits')->insert(['action' => 'تعديل', 'name' => "أثر $i", 'user_id' => $this->owner->id, 'created_at' => now()]);
        $h = $this->withHeaders($this->h($this->owner));
        $p1 = $h->getJson(self::B . 'activity')->assertOk()->json('data');
        $this->assertCount(30, $p1['items']);
        $p2 = $h->getJson(self::B . 'activity?before=' . $p1['next_before'])->assertOk()->json('data');
        $this->assertSame([], array_intersect(array_column($p1['items'], 'id'), array_column($p2['items'], 'id')));
        $this->assertLessThan($p1['next_before'], $p2['items'][0]['id']);
    }

    public function test_owner_reads_flow_runs_and_sets_state_idempotently(): void
    {
        $this->seedCore();
        $f = $this->flow();
        FlowRun::create(['flow_id' => $f->id, 'module' => 'tasks', 'record_id' => 'r1', 'event' => 'created', 'status' => 'failed', 'ms' => 12,
            'steps' => [['type' => 'notify', 'ok' => false, 'error' => 'password=Hunter2secret رُفض']]]);
        $h = $this->withHeaders($this->h($this->owner));

        $h->getJson(self::B . 'flows')->assertOk()->assertJsonPath('data.items.0.recent', ['failed'])
            ->assertJsonPath('data.items.0.actions.0.label', 'إشعار');
        $res = $h->getJson(self::B . "flows/{$f->id}")->assertOk()->assertJsonPath('data.runs.0.steps.0.ok', false);
        $this->assertStringNotContainsString('Hunter2secret', $res->getContent(), 'سرٌّ في رسالة الفشل');

        $h->putJson(self::B . "flows/{$f->id}", ['enabled' => false])->assertOk()->assertJsonPath('data.changed', true);
        $h->putJson(self::B . "flows/{$f->id}", ['enabled' => false])->assertOk()->assertJsonPath('data.changed', false);
        $this->assertFalse($f->fresh()->enabled);
        $this->assertSame(1, DB::table('audits')->where('action', 'تعطيل مسار')->where('record_id', $f->id)->count());
        $h->putJson(self::B . "flows/{$f->id}", ['enabled' => 'نعم'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $h->getJson(self::B . 'flows/none')->assertStatus(404);
    }

    public function test_freeze_is_immediate_but_lifting_needs_step_up(): void
    {
        $this->seedCore();
        $h = $this->withHeaders($this->h($this->owner));
        $h->putJson(self::B . 'security/freeze/exports', ['on' => true])->assertOk()->assertJsonPath('data.on', true);
        $this->assertTrue((bool) setting('security.freeze_exports'));
        $h->putJson(self::B . 'security/freeze/exports', ['on' => false])->assertStatus(428)
            ->assertJsonPath('code', 'STEP_UP_REQUIRED')->assertJsonPath('details.purpose', 'action:security:unfreeze');
        $this->assertTrue((bool) setting('security.freeze_exports'), 'رُفعت الفرملةُ بلا تصعيد');
        $h->putJson(self::B . 'security/freeze/other', ['on' => true])->assertStatus(404);
    }

    public function test_security_revokes_a_web_session_with_its_stamp(): void
    {
        $this->seedCore();
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('sessions_log')->insert(['id' => $id, 'user_id' => $this->owner->id, 'ip' => '10.1.1.9', 'device' => 'Chrome',
            'started_at' => now(), 'last_seen_at' => now(), 'revoked' => false]);
        $h = $this->withHeaders($this->h($this->owner));
        $s = $h->getJson(self::B . 'security')->assertOk()->json('data');
        $this->assertContains($id, array_column($s['sessions'], 'id'));
        $this->assertNotEmpty($s['checks']);
        $h->deleteJson(self::B . "security/sessions/$id")->assertOk();
        $this->assertTrue((bool) DB::table('sessions_log')->where('id', $id)->value('revoked'));
        $h->deleteJson(self::B . 'security/sessions/none')->assertStatus(404);
    }

    public function test_integrations_carry_no_secret_and_team_is_minimal_for_a_colleague(): void
    {
        $this->seedCore();
        $this->withHeaders($this->h($this->owner))->getJson(self::B . 'integrations')->assertOk()
            ->assertJsonStructure(['data' => ['items' => [['key', 'health', 'health_label', 'stats']]]]);

        $u = $this->user('peer');
        Employee::create(['name' => 'زميل', 'user_id' => $u->id, 'dept' => 'التقنية', 'status' => 'نشط', 'salary' => 987654]);
        $res = $this->withHeaders($this->h($u))->getJson(self::B . 'team')->assertOk();
        $this->assertNotSame('full', $res->json('data.mode'));
        $this->assertNull($res->json('data.departments.0.members.0.status'));
        $this->assertMaskedValueAbsent((string) $res->getContent(), '987654');
    }
}
