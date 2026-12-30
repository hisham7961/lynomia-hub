<?php

namespace Tests\Feature\Platform;

use App\Models\Company;
use App\Models\Flow;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Ops\Remediation;
use App\Support\Platform\FlowRunner;
use App\Support\Workforce\TaskOrigin;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** المهمّةُ المربوطة بمصدرها: معالجةُ النتائج (`Remediation`) ومهمّةُ مسار العمل (`FlowRunner`). */
class TaskOriginTest extends TestCase
{
    private Company $a;
    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'ألف']);
        $this->b = Company::create(['name_ar' => 'باء']);
    }

    private function isolated(string $mail, Company $c, ?array $matrix = null): User
    {
        $matrix ??= collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1]])->all();
        $role = Role::create(['name' => $mail, 'scope' => 'all', 'flags' => [], 'matrix' => $matrix]);

        return User::create(['name' => $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'companies' => [$c->id], 'password_changed_at' => now()]);
    }

    private function origin(Project $p, array $over = []): array
    {
        return $over + ['kind' => 'sales', 'module' => 'projects', 'record' => $p->id, 'key' => 'sales:drop:' . $p->id,
            'title' => 'هبوطُ المبيعات', 'body' => 'تفصيل', 'company_id' => null, 'project_id' => null, 'name' => null];
    }

    // ── المعالجة ──

    public function test_sales_findings_open_one_task_with_the_company_and_the_way_back(): void
    {
        $p = Project::create(['name' => 'مشروع ألف', 'status' => 'قيد التنفيذ', 'company_id' => $this->a->id]);
        $this->actingAs($this->owner);

        $one = Remediation::open($this->origin($p, ['link' => '/sales/board?m=1']));
        $two = Remediation::open($this->origin($p));
        $this->assertTrue($one['created']);
        $this->assertFalse($two['created']);
        $this->assertSame($one['task']->id, $two['task']->id);
        $t = $one['task']->fresh();
        $this->assertSame((string) $this->a->id, (string) $t->company_id, 'لم ترث شركةَ السجلّ');
        $this->assertSame('عالية', $t->priority);
        $this->assertSame('/sales/board?m=1', $t->meta['origin']['link']);
        $this->get("/m/tasks/{$t->id}")->assertOk()->assertSee('/sales/board?m=1');

        $bad = Remediation::open($this->origin($p, ['key' => 'sales:x', 'link' => 'https://evil.test']))['task'];
        $this->assertArrayNotHasKey('link', $bad->meta['origin']);
        $this->assertStringContainsString("/m/projects/{$p->id}", TaskOrigin::of($bad)['url']);
    }

    public function test_a_closed_task_is_not_returned_when_the_problem_comes_back(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        $this->actingAs($this->owner);
        $first = Remediation::open($this->origin($p))['task'];
        $first->update(['status' => 'مكتملة']);

        $again = Remediation::open($this->origin($p));
        $this->assertTrue($again['created'], 'أُعيدت مهمّةٌ مغلقة لمشكلةٍ عادت');
        $this->assertNotSame($first->id, $again['task']->id);
        $this->assertSame((string) $first->id, $again['task']->meta['origin']['previous']);
        $this->assertFalse(Remediation::open($this->origin($p))['created']);
        $this->assertSame($again['task']->id, Remediation::existing('sales:drop:' . $p->id)->id);

        $again['task']->delete();
        $this->assertTrue(Remediation::open($this->origin($p))['created'], 'المحذوفةُ لا تمنع');
    }

    /** مهمّةٌ فُتحت قبل جدول الربط تبقى هي المهمّة */
    public function test_tasks_opened_before_the_link_table_are_still_found(): void
    {
        $old = Task::create(['title' => 'قديمة', 'status' => 'جديدة', 'meta' => ['origin' => ['kind' => 'kpi', 'key' => 'kpi:1']]]);
        $this->actingAs($this->owner);
        $res = Remediation::open(['kind' => 'kpi', 'module' => null, 'record' => null, 'key' => 'kpi:1', 'title' => 'x', 'body' => 'y']);
        $this->assertSame([false, $old->id], [$res['created'], $res['task']->id]);
    }

    /** نقرةٌ أخرى سبقت بين الفحص والإنشاء — كان الفحصُ ثم الإنشاءُ يفتحان مهمّتين */
    public function test_a_rival_click_between_check_and_create_opens_one_task(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        $this->actingAs($this->owner);
        $rival = null;
        DB::listen(function ($q) use (&$rival, $p) {
            if ($rival !== null || ! str_starts_with($q->sql, 'select')
                || (! str_contains($q->sql, 'remediation_links') && ! str_contains($q->sql, 'origin'))) return;
            $rival = false;
            $rival = Remediation::open($this->origin($p))['task']->id;
        });
        $mine = Remediation::open($this->origin($p));
        $this->assertNotEmpty($rival);
        $this->assertSame(1, Task::count(), 'مهمّتان لنتيجةٍ واحدة');
        $this->assertSame($rival, $mine['task']->id);
    }

    public function test_the_sales_kind_is_refused_cleanly_from_the_generic_button(): void
    {
        $this->actingAs($this->owner)->post('/remediation', ['kind' => 'sales', 'ref' => 'x'])->assertStatus(422);
        $this->post('/remediation', ['kind' => 'nope'])->assertStatus(422);
    }

    public function test_the_way_back_is_hidden_from_who_cannot_open_the_source(): void
    {
        $p = Project::create(['name' => 'مشروع ألف', 'status' => 'قيد التنفيذ', 'company_id' => $this->a->id]);
        $this->actingAs($this->owner);
        $t = Remediation::open($this->origin($p, ['link' => '/sales/board']))['task'];

        $this->assertNotNull(TaskOrigin::of($t, $this->isolated('a@test.local', $this->a)));
        $this->assertNull(TaskOrigin::of($t, $this->isolated('b@test.local', $this->b)));
        $this->assertNull(TaskOrigin::of($t, $this->isolated('n@test.local', $this->a, ['tasks' => ['v' => 1]])));
    }

    // ── مسارُ العمل ──

    private function flow(string $module, array $action = []): void
    {
        Flow::create(['name' => 'متابعة', 'module' => $module, 'event' => 'created', 'enabled' => true, 'runs' => 0,
            'actions' => [$action + ['type' => 'task']]]);
    }

    public function test_a_flow_task_carries_the_company_so_the_name_stays_inside_it(): void
    {
        $this->flow('projects', ['text' => 'راجع {_display}']);
        $p = Project::create(['name' => 'صفقةٌ سرّيةٌ لألف', 'status' => 'قيد التنفيذ', 'company_id' => $this->a->id]);
        FlowRunner::fire('created', 'projects', $p);

        $t = Task::orderBy('id')->firstOrFail();
        $this->assertSame((string) $this->a->id, (string) $t->company_id);
        $this->assertSame(['flow', 'projects', (string) $p->id],
            [$t->meta['origin']['kind'], $t->meta['origin']['module'], $t->meta['origin']['record']]);

        $b = $this->isolated('b@test.local', $this->b);
        $this->actingAs($b)->get('/m/tasks')->assertOk()->assertDontSee('صفقةٌ سرّيةٌ لألف');
        $this->get("/m/tasks/{$t->id}")->assertNotFound();
        $this->actingAs($this->isolated('a@test.local', $this->a))->get("/m/tasks/{$t->id}")->assertOk()
            ->assertSee(route('m.show', ['projects', $p->id], false));
    }

    /** سجلٌّ بلا شركةٍ محجوبٌ عن المعزولين: مهمّتُه تُرى فلا تذكر اسمَه */
    public function test_a_record_without_a_company_is_not_named_in_the_task(): void
    {
        $this->flow('projects', ['text' => 'راجع {_display}']);
        $this->flow('projects');
        $p = Project::create(['name' => 'مشروعٌ بلا شركة', 'status' => 'قيد التنفيذ']);
        FlowRunner::fire('created', 'projects', $p);

        $this->assertSame(2, Task::count());
        foreach (Task::orderBy('id')->get() as $t) {
            $this->assertStringNotContainsString('مشروعٌ بلا شركة', $t->title . $t->description);
            $this->assertSame((string) $p->id, $t->meta['origin']['record']);
        }
        $this->actingAs($this->isolated('b@test.local', $this->b))->get('/m/tasks')->assertDontSee('مشروعٌ بلا شركة');
    }

    public function test_the_company_is_taken_from_the_parent_and_the_assignee_must_see_it(): void
    {
        $outsider = $this->isolated('b@test.local', $this->b);
        $insider = $this->isolated('a@test.local', $this->a);
        $this->flow('requests', ['assignee' => $outsider->id]);
        $this->flow('requests', ['assignee' => $insider->id]);
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ', 'company_id' => $this->a->id]);
        $class = '\\App\\Models\\' . hub_mod('requests')['model'];
        $req = $class::create(['title' => 'طلب', 'project_id' => $p->id, 'type' => 'ميزة', 'status' => 'جديد']);
        FlowRunner::fire('created', 'requests', $req);

        $tasks = Task::orderBy('id')->get();
        $this->assertCount(2, $tasks);
        $this->assertSame([(string) $this->a->id], $tasks->pluck('company_id')->map(fn ($v) => (string) $v)->unique()->values()->all());
        $this->assertEqualsCanonicalizing([null, (string) $insider->id], $tasks->pluck('assignee_id')->all());
        $this->assertStringContainsString('بلا مسؤول', $tasks->firstWhere('assignee_id', null)->description);
    }
}
