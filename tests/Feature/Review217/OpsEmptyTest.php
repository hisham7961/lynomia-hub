<?php

namespace Tests\Feature\Review217;

use App\Models\{Flow, FlowRun, Role, User};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

class OpsEmptyTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const GETS = ['ops/overview', 'ops/activity', 'ops/activity?before=0', 'ops/activity?before=x&module[]=a', 'ops/activity?before[]=1', 'ops/team', 'ops/kpis', 'ops/flows',
        'ops/flows?q[]=1&enabled[]=1', 'ops/flows/x', 'ops/integrations', 'ops/security', 'ops/options/users', 'ops/options/hr?q[]=1', 'ops/options/nope', 'ops/options/roles'];

    private function sweep(User $u): array
    {
        $h = ['Authorization' => 'Bearer ' . $this->mobileLogin($u)['access_token']];
        $bad = [];
        foreach (self::GETS as $g) {
            $r = $this->getJson('/api/mobile/v1/' . $g, $h);
            if ($r->status() >= 500) $bad[] = "$g → {$r->status()} " . Str::limit((string) $r->exception?->getMessage(), 120);
        }

        return $bad;
    }

    private function bare(): User
    {
        $r = Role::create(['name' => 'بلا', 'scope' => 'own', 'flags' => [], 'matrix' => []]);

        return User::create(['name' => 'بلا', 'email' => 'bare@t.local', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => ['00000000-0000-0000-0000-000000000000']]);
    }

    public function test_empty_database(): void
    {
        $this->seedCore();
        $this->assertSame([], array_merge($this->sweep($this->owner), $this->sweep($this->bare())));
    }

    /** الكود نُشر والهجرة لم تعمل بعد */
    public function test_code_before_migration(): void
    {
        $this->seedCore();
        $f = Flow::create(['name' => 'م', 'enabled' => true, 'module' => 'tasks', 'event' => 'created', 'actions' => [['type' => 'notify', 'to' => 'owner', 'text' => 'x']]]);
        Schema::drop('flow_runs');
        \App\Support\Platform\SchemaCache::flush();
        $bad = $this->sweep($this->owner);
        foreach (['/admin/flows', "/admin/flows/{$f->id}/runs", "/admin/flows/{$f->id}/edit", '/', '/admin/integrations'] as $u) {
            $r = $this->actingAs($this->owner)->get($u);
            if ($r->status() >= 500) $bad[] = "$u → {$r->status()} " . Str::limit((string) $r->exception?->getMessage(), 120);
        }
        $r = $this->actingAs($this->owner)->post('/m/tasks', ['title' => 'مهمة', '_token' => csrf_token()]);
        if ($r->status() >= 500) $bad[] = 'store ' . $r->status();
        $this->artisan('hub:automation')->run();
        $this->assertSame([], $bad);
    }

    /** أشكالُ أفعالٍ ناقصة في مسارٍ قديم */
    public function test_flow_with_odd_actions_and_runs(): void
    {
        $this->seedCore();
        $f = Flow::create(['name' => 'م', 'enabled' => true, 'module' => 'gone', 'event' => 'zzz', 'actions' => [['type' => 'weird'], []]]);
        DB::table('flows')->insert(['id' => $n = (string) Str::uuid(), 'name' => 'n', 'module' => 'tasks', 'event' => 'created', 'actions' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([null, '[]', '{}', '[{"type":"notify","ok":false,"error":"x"}]'] as $s) {
            DB::table('flow_runs')->insert(['flow_id' => $f->id, 'module' => 'gone', 'record_id' => 'x', 'event' => 'created', 'status' => 'odd', 'steps' => $s ?? '[]', 'created_at' => now()]);
        }
        $h = ['Authorization' => 'Bearer ' . $this->mobileLogin($this->owner)['access_token']];
        $bad = $this->sweep($this->owner);
        foreach ([$f->id, $n] as $id) {
            if (($c = $this->getJson("/api/mobile/v1/ops/flows/$id", $h))->status() >= 500) $bad[] = 'api ' . $c->exception?->getMessage();
            foreach (["/admin/flows", "/admin/flows/$id/runs", "/admin/flows/$id/edit"] as $u) {
                $r = $this->actingAs($this->owner)->get($u);
                if ($r->status() >= 500) $bad[] = "$u " . Str::limit((string) $r->exception?->getMessage(), 160);
            }
        }
        $this->assertSame([], $bad);
    }
}
