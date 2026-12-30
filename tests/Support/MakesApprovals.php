<?php

namespace Tests\Support;

use App\Models\Approval;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\ApprovalService;
use Illuminate\Http\Request;

/** بناءُ طلبات الموافقة من بابها الحقيقيّ — لاختبارات المحتوى والعمر والسلسلة */
trait MakesApprovals
{
    /** معتمِدٌ غيرُ مالك: راية الاعتماد، وعرضٌ وإضافةٌ وتعديلٌ على الوحدات كلِّها إلا ما استُثني */
    protected function approver(string $mail, array $role = [], array $user = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $r = Role::create($role + ['name' => 'معتمِد ' . $mail, 'scope' => 'all', 'flags' => ['approve' => 1], 'matrix' => $all]);

        // `password_set_by` فارغ: اختار كلمتَه بنفسه. وإلا نُسبت إلى من دخل الاختبارُ به، وقد يكون صاحبَ الطلب
        return User::create($user + ['name' => $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'password_set_by' => null,
            'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    protected function aTask(array $more = []): Task
    {
        return Task::create($more + ['title' => 'مهمة', 'status' => 'جديدة',
            'project_id' => Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ'])->id]);
    }

    /** طلبُ عملٍ بلا وحدة (شراءٌ أو مصروف) كما يكتبه صاحبُه */
    protected function workRequest(User $by, ?User $approver = null, array $more = []): Approval
    {
        $this->actingAs($by);
        $ap = Approval::create($more + ['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'amount' => 1500, 'currency' => 'د.ك',
            'reason' => 'الطابعةُ الحالية تعطّلت', 'status' => 'معلّق', 'requested_by' => $by->id,
            'approver_id' => ($approver ?? $this->owner)->id]);
        $ap->forceFill(['created_by' => $by->id])->saveQuietly();

        return $ap->fresh();
    }

    /** عمليةٌ محميّةٌ تُصفّ من السكّة نفسها التي يستعملها النموذج */
    protected function protectedEdit(User $by, Task $t, array $payload, ?array $only = null): Approval
    {
        $this->actingAs($by);

        return ApprovalService::submit(hub_mod('tasks'), 'tasks', 'e', $t->fresh(), Request::create('/', 'POST', $payload), $only);
    }

    protected function protectedDelete(User $by, Task $t): Approval
    {
        $this->actingAs($by);

        return ApprovalService::submit(hub_mod('tasks'), 'tasks', 'd', $t->fresh(), Request::create('/', 'POST'));
    }
}
