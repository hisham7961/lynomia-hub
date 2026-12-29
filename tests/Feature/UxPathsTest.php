<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Tests\TestCase;

/** واجهةُ «المسارات»: أعدادُها لا تتجاوز ما يراه القارئ، والسكةُ لا تعرض ما لا يملكه، والقرارُ يُختم بحالته. */
class UxPathsTest extends TestCase
{
    private function user(string $scope, array $matrix, ?array $rules = null): User
    {
        $role = Role::create(['name' => 'دور ' . uniqid(), 'scope' => $scope, 'flags' => [], 'matrix' => $matrix, 'field_rules' => $rules]);

        return User::create(['name' => 'قارئ', 'email' => uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** أعدادُ المحطات كما تُرسم: اسمُ الحالة ⇒ العدد */
    private function stations(string $html): array
    {
        preg_match_all('~<i>([\d,]+)</i><em>([^<]+)</em>~u', $html, $m);

        return array_combine($m[2], array_map('intval', $m[1]));
    }

    public function test_station_counts_never_exceed_the_reader_scope(): void
    {
        $this->seedCore();
        $me = $this->user('proj', ['tasks' => ['v' => 1]]);
        $opt = hub_status_field('tasks')['options'];
        foreach ([$me->id, null, null] as $who) {
            Task::create(['title' => 'مهمة', 'status' => $opt[0], 'assignee_id' => $who, 'created_by' => $this->owner->id]);
        }

        $all = $this->stations($this->actingAs($this->owner)->get('/m/tasks?shape=table')->assertOk()->getContent());
        $mine = $this->stations($this->actingAs($me)->get('/m/tasks?shape=table')->assertOk()->getContent());
        $this->assertGreaterThanOrEqual(3, $all[$opt[0]], 'المالكُ يعدّ الثلاث');
        $this->assertSame(1, $mine[$opt[0]] ?? null, 'المعزولُ لا يُعدّ له إلا ما يراه');
    }

    public function test_stations_respect_search_but_ignore_the_status_filter(): void
    {
        $this->seedCore();
        $opt = hub_status_field('tasks')['options'];
        Task::create(['title' => 'زعفران أول', 'status' => $opt[0]]);
        Task::create(['title' => 'زعفران ثان', 'status' => $opt[1]]);
        $st = $this->stations($this->actingAs($this->owner)->get('/m/tasks?shape=table&q=زعفران&status=' . urlencode($opt[0]))->getContent());
        $this->assertSame([1, 1], [$st[$opt[0]] ?? null, $st[$opt[1]] ?? null]);
    }

    public function test_hidden_status_field_draws_no_stations(): void
    {
        $this->seedCore();
        $opt = hub_status_field('tasks')['options'];
        Task::create(['title' => 'مهمة', 'status' => $opt[0]]);
        $u = $this->user('all', ['tasks' => ['v' => 1]], ['tasks' => [hub_status_field('tasks')['key'] => 'hide']]);
        foreach (['table', 'face'] as $shape) {
            $html = $this->actingAs($u)->get("/m/tasks?shape={$shape}")->assertOk()->getContent();
            $this->assertStringNotContainsString('class="stn"', $html);
            $this->assertStringNotContainsString('class="fx-line"', $html);
        }
    }

    public function test_approval_map_drops_a_hidden_amount(): void
    {
        $this->seedCore();
        foreach ([1, 2] as $i) Approval::create(['title' => "طلب {$i}", 'type' => 'مصروف', 'status' => 'معلّق', 'amount' => 918273, 'requested_by' => $this->owner->id]);
        $this->actingAs($this->owner)->get('/m/approvals')->assertOk()->assertSee('918,273');
        $u = $this->user('all', ['approvals' => ['v' => 1]], ['approvals' => ['amount' => 'hide']]);
        $html = $this->actingAs($u)->get('/m/approvals')->assertOk()->getContent();
        $this->assertStringContainsString('<ux-lines', $html);
        $this->assertMaskedValueAbsent($html, '918,273');
    }

    public function test_decided_approval_is_stamped_and_pending_is_not(): void
    {
        $this->seedCore();
        $p = Approval::create(['title' => 'أ', 'type' => 'مصروف', 'status' => 'معلّق']);
        $d = Approval::create(['title' => 'ب', 'type' => 'مصروف', 'status' => 'مرفوض', 'decided_by' => $this->owner->id, 'decided_at' => now()]);
        $this->actingAs($this->owner)->get("/m/approvals/{$p->id}")->assertOk()->assertDontSee('apstamp', false);
        $this->actingAs($this->owner)->get("/m/approvals/{$d->id}")->assertOk()->assertSee('class="apstamp no"', false);
    }

    public function test_rail_offers_only_what_the_reader_may_open(): void
    {
        $this->seedCore();
        $html = $this->actingAs($this->user('proj', ['tasks' => ['v' => 1]]))->get('/')->assertOk()->getContent();
        $rail = substr($html, strpos($html, 'class="uxrail"'), 9000);
        $rail = substr($rail, 0, strpos($rail, '</nav>'));
        $this->assertStringNotContainsString('/m/approvals', $rail);
        $this->assertStringNotContainsString('popovertarget="adminpanel"', $rail);
        $this->assertStringNotContainsString(route('workspace', 'finance'), $rail);
    }

    public function test_command_bar_offers_ask_only_to_those_allowed(): void
    {
        $this->seedCore();
        $url = '/search/mini?q=' . urlencode('كم مهمة متأخرة');
        $can = \App\Support\Ai\Ask\AskPolicy::canAsk($this->owner);
        $r = $this->actingAs($this->owner)->get($url)->assertOk();
        $can ? $r->assertSee('askit', false) : $r->assertDontSee('askit', false);
        $c = $this->user('own', []);
        $this->assertSame(\App\Support\Ai\Ask\AskPolicy::canAsk($c), str_contains($this->actingAs($c)->get($url)->getContent(), 'askit'));
    }

    public function test_shared_layer_files_match_their_source(): void
    {
        exec('command -v node', $o, $no);
        if ($no) $this->markTestSkipped('node غير متاح');
        exec('node ' . escapeshellarg(base_path('design/build.mjs')) . ' --check 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }
}
