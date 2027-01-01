<?php

namespace Tests\Feature\Review32;

use App\Models\Approval;
use App\Models\Idea;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Collaboration\CommentActions;
use App\Support\Collaboration\CommentService;
use App\Support\Platform\ApprovalService;
use Tests\TestCase;

/** المراجعةُ الخامسة: البوّابةُ جديدةٌ على من تحدّه مشاريعُه، فما كان يعمله كلَّ يومٍ يبقى يعمله */
class AccessLimitsReviewTest extends TestCase
{
    private User $u;

    private Project $mine;

    private Project $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'approve' => 1];
        $role = Role::create(['name' => 'دور', 'scope' => 'proj', 'flags' => ['approve' => 1, 'combine' => 1],
            'matrix' => array_fill_keys(['tasks', 'projects', 'updates', 'ideas', 'approvals'], $all)]);
        $this->u = User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->mine = Project::create(['name' => 'مشروعي', 'manager_id' => $this->u->id]);
        $this->other = Project::create(['name' => 'مشروع غيري']);
    }

    private function assigned(): Task
    {
        return Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'project_id' => $this->other->id, 'assignee_id' => $this->u->id]);
    }

    public function test_a_task_assigned_outside_his_projects_is_worked_on(): void
    {
        $t = $this->assigned();
        $this->actingAs($this->u)->post(route('m.status', ['tasks', $t->id]), ['status' => 'قيد التنفيذ']);
        $this->assertSame('قيد التنفيذ', $t->fresh()->status);
        $this->post(route('m.store', 'updates'), ['taskId' => $t->id, 'projectId' => $this->mine->id, 'hours' => 2, 'workDate' => now()->toDateString(), 'done' => 'عمل'])->assertSessionHasNoErrors();
        $this->assertSame([1, 2.0], [WorkUpdate::count(), (float) $t->fresh()->act_h]);
        $c = CommentService::create($this->u, 'tasks', (string) $t->id, 'تعليق');
        CommentActions::toTask($this->u, $c);
        $this->assertSame(2, Task::count());
    }

    /** طلبٌ على مهمّةٍ مُسندةٍ إلى المعتمِد: القائمةُ تعرضها له ونطاقُ الحسم يقبلها */
    public function test_he_decides_a_request_on_a_task_assigned_to_him(): void
    {
        foreach (['reject', 'approve'] as $do) {
            $t = $this->assigned();
            $a = Approval::create(['title' => 'طلب', 'type' => 'عملية محمية', 'status' => 'معلّق', 'mod' => 'tasks', 'record_id' => $t->id, 'op' => 'd', 'payload' => [],
                'project_id' => $this->other->id, 'approver_id' => $this->u->id, 'requested_by' => $this->owner->id]);
            $this->actingAs($this->u);
            $res = ApprovalService::decide($a->id, $do, $this->u, ['note' => 'سبب']);
            $this->assertTrue($res->decided(), $do . ' ' . $res->reason);
            auth()->logout();
        }
    }

    public function test_he_turns_his_idea_into_a_project(): void
    {
        $i = Idea::create(['title' => 'فكرة', 'status' => 'معتمدة', 'project_id' => null]);
        $i->forceFill(['created_by' => $this->u->id])->save();
        $this->actingAs($this->u);
        $this->u->visibleProjectIds();
        $r = $this->post(route('ideas.promote', $i->id));
        $this->assertSame(1, Project::where('name', 'like', '%فكرة%')->count(), $r->getStatusCode() . ' ' . $r->exception?->getMessage());
        $this->assertNotNull($i->fresh()->project_id);
    }
}
