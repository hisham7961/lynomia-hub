<?php

namespace Tests\Feature;

use App\Models\{HubNotification, Role, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** ما أثبتته المراجعةُ المستقلّة قبل دمج v2.635: كلُّ اختبارٍ سقط على ما قبله */
class MergeReviewTest extends TestCase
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
        $this->assertSame(403, $web);
        $home = $this->actingAs($u)->get('/')->getContent();
        $this->assertStringNotContainsString('203.0.113.9', $home);
        auth()->logout();
        $tok = $this->mobileLogin($u)['access_token'];
        $j = $this->getJson('/api/mobile/v1/ops/activity', ['Authorization' => "Bearer {$tok}"])->assertOk()->json();
        $this->assertStringNotContainsString('203.0.113.9', json_encode($j, JSON_UNESCAPED_UNICODE));
    }

    public function test_view_only_reader_does_not_get_the_hidden_total(): void
    {
        $this->seedCore();
        $doc = new \App\Models\FinDocument;
        $doc->forceFill(['doc_no' => 'INV-1', 'kind' => (string) collect(hub_mod('fin')['fields'])->firstWhere('key', 'kind')['options'][0], 'state' => 'مدفوعة جزئياً', 'total' => 987654, 'paid' => 1000, 'meta' => ['payments' => [['amount' => 1000, 'at' => '2026-12-01']]]])->save();
        $r = Role::create(['name' => 'ع', 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1, 'fieldsec' => 1]], 'field_rules' => ['fin' => ['total' => 'hide', 'amount' => 'hide']]]);
        $u = User::create(['name' => 'ق', 'email' => 'f@t.local', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->assertSame('hide', hub_field_mode($u, 'fin', 'total'));
        $h = str_replace(',', '', self::withoutOpaqueIds($this->actingAs($u)->get("/m/fin/{$doc->id}")->assertOk()->getContent()));
        $this->assertStringContainsString('1000', $h);
        preg_match_all('/.{60}(987654|986654).{30}/u', $h, $m);
        $this->assertSame([], $m[0]);
    }

    /** كلُّ مرجعٍ يشير إليه حقلٌ يُطلب من ops/options ولا يُجاب بـ٥٠٠ — جدولٌ بلا `deleted_at` يسقط على MySQL وحدها */
    public function test_every_ref_answers(): void
    {
        $this->seedCore();
        $refs = [];
        foreach (hub_modules() as $mk => $d) foreach ($d['fields'] as $f) if (($f['type'] ?? '') === 'ref') $refs[$f['ref']][] = "$mk.{$f['key']}";
        $h = ['Authorization' => 'Bearer ' . $this->mobileLogin($this->owner)['access_token']];
        $bad = [];
        foreach ($refs as $ref => $from) {
            $r = $this->getJson("/api/mobile/v1/ops/options/{$ref}", $h);
            if ($r->status() !== 200) $bad[] = "$ref ({$r->status()}) من " . implode(' ', array_slice($from, 0, 3));
        }
        $this->assertGreaterThan(40, count($refs));
        $this->assertSame([], $bad);
    }

    /** مبلغٌ محجوبٌ لا تملأه خانةُ الدفع عن صاحب التعديل، والمدفوعُ المحجوبُ يحجب سجلَّه */
    public function test_an_editor_does_not_read_hidden_amounts_from_the_payment_forms(): void
    {
        $this->seedCore();
        $doc = new \App\Models\FinDocument;
        $doc->forceFill(['doc_no' => 'INV-2', 'kind' => (string) collect(hub_mod('fin')['fields'])->firstWhere('key', 'kind')['options'][0], 'state' => 'مدفوعة جزئياً', 'total' => 987654, 'paid' => 123321, 'meta' => ['payments' => [['amount' => 123321, 'at' => '2026-12-01']]]])->save();
        foreach (['total' => ['987654', '864333'], 'paid' => ['123321', '864333']] as $hide => $secrets) {
            $u = $this->user(['fin' => ['v' => 1, 'e' => 1, 'fieldsec' => 1]]);
            $u->role->forceFill(['field_rules' => ['fin' => [$hide => 'hide', 'amount' => 'hide']]])->save();
            $html = str_replace(',', '', self::withoutOpaqueIds($this->actingAs($u->fresh())->get("/m/fin/{$doc->id}")->assertOk()->getContent()));
            $this->assertStringContainsString('سجّل الدفعة', $html);
            foreach ($secrets as $s) $this->assertStringNotContainsString($s, $html, "{$hide}: {$s}");
        }
    }

    /** القفلُ «قراءةٌ فقط» لا إذنُ كشف: قاعدةُ «مخفي» على حقلٍ مقفول تُحترم */
    public function test_a_locked_field_can_still_be_hidden(): void
    {
        $this->seedCore();
        $seen = 0;
        foreach (hub_modules() as $mk => $def) {
            foreach ($def['fields'] as $f) {
                if (empty($f['locked'])) continue;
                $seen++;
                $u = $this->user([$mk => ['v' => 1, 'e' => 1, 'fieldsec' => 1]]);
                $this->assertSame('ro', hub_field_mode($u, $mk, $f['key']));
                $u->role->forceFill(['field_rules' => [$mk => [$f['key'] => 'hide']]])->save();
                $this->assertSame('hide', hub_field_mode($u->fresh(), $mk, $f['key']), "{$mk}.{$f['key']}");
                $this->assertSame('ro', hub_field_mode($this->owner, $mk, $f['key']));
            }
        }
        $this->assertGreaterThan(0, $seen);
    }

    /** علمُ التدقيق يرى أحداثَ النظام، وغيرُه يرى ما فعله هو منها */
    public function test_system_events_reach_the_audit_flag_and_their_own_actor(): void
    {
        $this->seedCore();
        $u = $this->user(['tasks' => ['v' => 1]]);
        $auditor = $this->user(['tasks' => ['v' => 1]], ['audit' => 1]);
        DB::table('audits')->insert(['action' => 'دخول', 'module' => null, 'name' => 'دخولي', 'user_id' => $u->id, 'created_at' => now()]);
        DB::table('audits')->insert(['action' => 'دخول فاشل', 'module' => null, 'name' => 'غريب', 'created_at' => now()]);
        $names = fn (User $x) => \App\Support\Insights\ActivityFeed::query($x)->pluck('audits.name')->all();
        $this->assertContains('دخولي', $names($u));
        $this->assertNotContains('غريب', $names($u));
        $this->assertContains('غريب', $names($auditor));
    }

    /** آخرُ التشغيلات لكلِّ مسار: العددُ والترتيبُ، ولو زادت المساراتُ على دفعةِ استعلامٍ واحدة */
    public function test_recent_flow_runs_are_the_latest_of_each_flow_in_order(): void
    {
        $ids = array_map(fn () => (string) Str::uuid(), range(1, 130));
        $rows = [];
        for ($n = 0; $n < 5; $n++) foreach ($ids as $id) $rows[] = ['flow_id' => $id, 'module' => 'tasks', 'record_id' => 'r', 'event' => 'created', 'status' => 'ok', 'steps' => '[]', 'created_at' => now()];
        foreach (array_chunk($rows, 100) as $c) DB::table('flow_runs')->insert($c);
        $got = \App\Support\Platform\FlowMonitor::recent([...$ids, $ids[0]], 3);
        $this->assertCount(130, $got);
        foreach ($ids as $id) {
            $this->assertSame(DB::table('flow_runs')->where('flow_id', $id)->orderByDesc('id')->limit(3)->pluck('id')->reverse()->values()->all(), $got[$id]->pluck('id')->all());
        }
    }
}
