<?php

namespace Tests\Feature\Review217;

use App\Models\{Role, User, Server, Employee, HubNotification};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

class LeakTest extends TestCase
{
    use InteractsWithMobileAuth;

    private function user(array $matrix, array $flags = [], array $extra = []): User
    {
        $r = Role::create(['name' => 'r' . Str::random(5), 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'قارئ', 'email' => Str::random(6) . '@t.local', 'password' => 'Secret!2026x',
            'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()] + $extra);
    }

    private function row(string $mk, array $vals): string
    {
        $def = hub_mod($mk);
        $class = '\\App\\Models\\' . $def['model'];
        $m = new $class;
        $m->forceFill($vals)->save();

        return (string) $m->id;
    }

    /** الويب يعرض «—» لاسم الحافة لمن لا يرى وحدتها؛ والجوال يعيد الاسم */
    public function test_edge_name_is_not_returned_to_a_reader_without_the_target_module(): void
    {
        $this->seedCore();
        $hr = $this->row('hr', ['name' => 'سرّيّ الاسم الوظيفي']);
        $srv = $this->row('servers', ['name' => 'خادم-١', 'hr_id' => $hr]);
        $u = $this->user(['servers' => ['v' => 1]]);

        $web = $this->actingAs($u)->get("/m/servers/{$srv}")->assertOk()->getContent();
        $this->assertStringNotContainsString('سرّيّ الاسم', $web, 'الويب نفسه يسرّب');
        $list = $this->actingAs($u)->get('/m/servers')->assertOk()->getContent();
        $this->assertStringNotContainsString('سرّيّ الاسم', $list, 'قائمة الويب نفسها تسرّب');
        auth()->logout();

        $tok = $this->mobileLogin($u)['access_token'];
        $one = $this->getJson("/api/mobile/v1/servers/{$srv}", ['Authorization' => "Bearer {$tok}"])->assertOk();
        $this->assertStringNotContainsString('سرّيّ الاسم', json_encode($one->json(), JSON_UNESCAPED_UNICODE), 'الجوال يعيد اسم الحافة المحجوب');
    }

    public function test_endpoint_record_in_notification_detail_needs_fleet_gate(): void
    {
        $this->seedCore();
        $ep = $this->row('endpoints', ['hostname' => 'DEVICE-SECRET-77', 'device_uuid' => 'uuid-secret-77']);
        $u = $this->user(['endpoints' => ['v' => 1]]);
        $this->actingAs($u)->get("/m/endpoints/{$ep}")->assertForbidden();
        $n = HubNotification::create(['user_id' => $u->id, 'kind' => 'alert', 'text' => 'تنبيه', 'module' => 'endpoints', 'record_id' => $ep, 'read' => false, 'created_at' => now()]);
        $html = $this->actingAs($u)->get('/notifications?n=' . $n->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('DEVICE-SECRET-77', $html);
    }

    public function test_array_inputs_do_not_500(): void
    {
        $this->seedCore();
        $bad = [];
        foreach (['/notifications?n[]=x', '/notifications?p[]=x', '/m/projects?face[]=x', '/m/projects?view[]=x', '/calendar?m[]=x', '/calendar?w[]=x', '/calendar?view[]=x',
            '/admin/flows?tab[]=x', '/admin/flows?f[]=x', '/admin/flows?q[]=x', '/search?q[]=x', '/approvals?s[]=1', '/feed?t[]=x', '/admin/errors?q[]=x'] as $u) {
            $c = $this->actingAs($this->owner)->get($u)->getStatusCode();
            if ($c >= 500) $bad[] = "$u → $c";
        }
        $this->assertSame([], $bad);
    }

    public function test_activity_feed_does_not_show_security_events_to_a_plain_employee(): void
    {
        $this->seedCore();
        DB::table('audits')->insert(['action' => 'دخول فاشل', 'module' => null, 'name' => 'ceo@corp.local — 203.0.113.9', 'created_at' => now()]);
        for ($i = 0; $i < 12; $i++) DB::table('audits')->insert(['action' => 'تعديل', 'module' => null, 'name' => 'ضجيج ' . $i, 'created_at' => now()]);
        $u = $this->user(['tasks' => ['v' => 1]]);
        $web = $this->actingAs($u)->get('/admin/activity')->getStatusCode();
        fwrite(STDERR, "\nweb /admin/activity=$web /activity=" . $this->actingAs($u)->get('/activity')->getStatusCode() . "\n");
        $home = $this->actingAs($u)->get('/')->getContent();
        fwrite(STDERR, 'home shows: ' . var_export(str_contains($home, '203.0.113.9'), true) . "\n");
        auth()->logout();
        $tok = $this->mobileLogin($u)['access_token'];
        $j = $this->getJson('/api/mobile/v1/ops/activity', ['Authorization' => "Bearer {$tok}"])->assertOk()->json();
        $this->assertStringNotContainsString('203.0.113.9', json_encode($j, JSON_UNESCAPED_UNICODE));
    }
}
