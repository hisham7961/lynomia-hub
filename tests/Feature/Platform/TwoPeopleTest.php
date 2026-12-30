<?php

namespace Tests\Feature\Platform;

use App\Models\AiProposal;
use App\Models\Approval;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** من طلب لا يحسم — محرّكُ الموافقات والشراءُ والرواتب، وسببُ الرفض، والنسخةُ التي رآها الحاسم. */
class TwoPeopleTest extends TestCase
{
    private Role $approver;

    private function approver(string $mail, array $more = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1]])->all();
        $this->approver ??= Role::create(['name' => 'معتمِد', 'scope' => 'all', 'flags' => ['approve' => 1], 'matrix' => $all]);

        return User::create($more + ['name' => $mail, 'email' => $mail, 'password' => 'Secret!2026x',
            'role_id' => $this->approver->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function task(): Task
    {
        return Task::create(['title' => 'مهمة', 'status' => 'جديدة',
            'project_id' => Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ'])->id]);
    }

    private function request(User $by, ?User $approver = null, array $more = []): Approval
    {
        $ap = Approval::create($more + ['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'status' => 'معلّق',
            'requested_by' => $by->id, 'approver_id' => ($approver ?? $by)->id]);
        $ap->forceFill(['created_by' => $by->id])->saveQuietly();

        return $ap;
    }

    private function exceptions(): int
    {
        return DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->count();
    }

    // ── المحرّك العامّ ──

    public function test_a_non_owner_cannot_decide_their_own_request(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        $other = $this->approver('other@test.local');
        $t = $this->task();
        $protected = Approval::create(['title' => 'تعديل مهمة', 'type' => 'عملية محمية', 'status' => 'معلّق', 'mod' => 'tasks', 'op' => 'e',
            'record_id' => $t->id, 'payload' => ['status' => 'قيد التنفيذ'], 'requested_by' => $me->id]);
        $work = $this->request($me, $me);

        foreach ([$protected, $work] as $ap) {
            $this->actingAs($me)->post("/approvals/{$ap->id}/approve")->assertForbidden();
            $this->actingAs($me)->post("/approvals/{$ap->id}/reject")->assertForbidden();
            $this->assertNull($ap->fresh()->decided_at, 'حسم طلبَ نفسه');
        }
        $this->assertSame('جديدة', $t->fresh()->status);

        // ومن قدّمه باسم غيره صاحبُه أيضاً — وإلا فُرّغت القاعدةُ بتبديل خانة
        $asOther = $this->request($me, $me);
        $asOther->forceFill(['requested_by' => $other->id])->saveQuietly();
        $this->actingAs($me)->post("/approvals/{$asOther->id}/approve")->assertForbidden();

        $this->actingAs($other)->post("/approvals/{$protected->id}/approve")->assertRedirect();
        $this->assertSame('قيد التنفيذ', $t->fresh()->status, 'الاعتمادُ بيد غيره يمضي كما كان');
        $this->assertSame(0, $this->exceptions());
    }

    public function test_the_owner_may_and_it_is_recorded_as_an_exception(): void
    {
        $this->seedCore();
        $ap = $this->request($this->owner);
        $this->actingAs($this->owner)->post("/approvals/{$ap->id}/approve")->assertRedirect();
        $this->assertSame('معتمد', $ap->fresh()->status);

        $row = DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->where('record_id', $ap->id)->first();
        $this->assertNotNull($row, 'حسم المالكُ طلبَ نفسه بلا أثرٍ يقول إنّه استثناء');
        $this->assertSame((string) $this->owner->id, (string) $row->user_id);

        // وطلبُ غيره ليس استثناءً
        $theirs = $this->request($this->employee, $this->owner);
        $this->post("/approvals/{$theirs->id}/approve")->assertRedirect();
        $this->assertSame(1, $this->exceptions());
    }

    public function test_the_screens_do_not_offer_what_is_refused(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        $mine = $this->request($me, $me);
        $theirs = $this->request($this->employee, $me);

        $this->actingAs($me)->get("/m/approvals/{$mine->id}")->assertOk()
            ->assertDontSee(route('approvals.approve', $mine->id))->assertSee('لا يحسم أحدٌ طلبَه');
        $this->actingAs($me)->get("/m/approvals/{$theirs->id}")->assertOk()
            ->assertSee(route('approvals.approve', $theirs->id));

        $this->assertFalse(hub_approval_waits_on($me, $mine));
        $this->assertTrue(hub_approval_waits_on($me, $theirs));
        $this->assertSame([$theirs->id], hub_approvals_awaiting($me)->pluck('id')->all());
        $urls = collect(\App\Support\Collaboration\Inbox::items($me))->where('kind', 'approval')->pluck('url')->all();
        $this->assertSame([route('m.show', ['approvals', $theirs->id])], $urls);
    }

    public function test_a_new_request_is_assigned_to_someone_other_than_its_author(): void
    {
        $this->seedCore();
        $me = $this->approver('a-me@test.local', ['name' => 'أ']);
        $this->actingAs($me);
        $t = $this->task();
        $ap = ApprovalService::submit(hub_mod('tasks') + ['key' => 'tasks'], 'tasks', 'd', $t, request());
        $this->assertNotNull($ap->approver_id);
        $this->assertNotSame((string) $me->id, (string) $ap->approver_id);
    }

    public function test_the_rejection_reason_stays_on_the_request(): void
    {
        $this->seedCore();
        $ap = $this->request($this->employee, $this->owner);
        $this->actingAs($this->owner)->post("/approvals/{$ap->id}/reject", ['note' => 'الميزانية استُنفدت'])->assertRedirect();
        $this->assertSame('الميزانية استُنفدت', $ap->fresh()->decision_note);
        $this->get("/m/approvals/{$ap->id}")->assertOk()->assertSee('الميزانية استُنفدت');
    }

    /** نطاقُ الحاسم هو نطاقُ `$approver` لا نطاقُ من يحمل الجلسة */
    public function test_the_scope_checked_is_the_approvers_not_the_sessions(): void
    {
        $this->seedCore();
        $a = Company::create(['name_ar' => 'ألف']);
        $b = Company::create(['name_ar' => 'باء']);
        $onlyB = $this->approver('b@test.local', ['companies' => [$b->id]]);
        $pa = Project::create(['name' => 'مشروع ألف', 'status' => 'قيد التنفيذ', 'company_id' => $a->id]);
        $guarded = Approval::create(['title' => 'تعديل مشروع', 'type' => 'عملية محمية', 'status' => 'معلّق', 'mod' => 'projects', 'op' => 'e',
            'record_id' => $pa->id, 'payload' => ['name' => 'آخر'], 'requested_by' => $this->employee->id]);
        $work = $this->request($this->employee, $onlyB, ['project_id' => $pa->id]);

        $this->actingAs($this->owner);   // الجلسةُ للمالك، والقرارُ يُنسب لمعتمِد «باء»
        foreach ([$guarded, $work] as $ap) {
            $res = ApprovalService::decide($ap->id, 'approve', $onlyB);
            $this->assertSame(ApprovalService::FORBIDDEN, $res->code, 'حُسم بنطاق صاحب الجلسة');
        }
        $this->assertSame('مشروع ألف', $pa->fresh()->name);
    }

    public function test_a_request_changed_after_it_was_read_is_not_decided_blindly(): void
    {
        $this->seedCore();
        $ap = $this->request($this->employee, $this->owner, ['amount' => 50]);
        $seen = (int) $ap->fresh()->version;
        $ap->fresh()->update(['amount' => 5000]);

        $this->actingAs($this->owner)->post("/approvals/{$ap->id}/approve", ['seen' => $seen])->assertSessionHasErrors('approval');
        $this->assertNull($ap->fresh()->decided_at, 'اعتُمد خمسةُ آلافٍ بعينٍ رأت خمسين');

        $this->get("/m/approvals/{$ap->id}")->assertSee('name="seen" value="' . $ap->fresh()->version . '"', false);
        $this->post("/approvals/{$ap->id}/approve", ['seen' => $ap->fresh()->version])->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $ap->fresh()->status);
    }

    /** لا قرارَ باسم هويّةٍ مصنوعةٍ في الذاكرة — كهويّات خدمات الذكاء — ولا بحسابٍ موقوف */
    public function test_an_unsaved_or_suspended_identity_decides_nothing(): void
    {
        $this->seedCore();
        $ap = $this->request($this->employee, $this->owner);
        $ghost = (new User(['name' => 'خدمة', 'status' => 'نشط']))->setRelation('role', $this->owner->role);
        $this->assertSame(ApprovalService::FORBIDDEN, ApprovalService::decide($ap->id, 'approve', $ghost)->code);
        $off = $this->approver('off@test.local', ['status' => 'موقوف']);
        $ap->forceFill(['approver_id' => $off->id])->saveQuietly();
        $this->assertSame(ApprovalService::FORBIDDEN, ApprovalService::decide($ap->id, 'approve', $off)->code);
        $this->assertNull($ap->fresh()->decided_at);
    }

    // ── الشراء ──

    private function purchase(User $by, string $status = 'بانتظار الاعتماد'): Purchase
    {
        $p = Purchase::create(['doc_no' => 'PO-' . uniqid(), 'status' => $status, 'amount' => 100, 'date' => now()->toDateString()]);
        $p->forceFill(['created_by' => $by->id])->saveQuietly();

        return $p;
    }

    public function test_purchases_are_not_approved_by_who_made_or_sent_them(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        $other = $this->approver('other@test.local');

        $mine = $this->purchase($me);
        $this->actingAs($me)->post("/purchase/{$mine->id}/act", ['do' => 'approve'])->assertForbidden();
        $this->get("/m/purchases/{$mine->id}")->assertOk()->assertDontSee('name="do" value="approve"', false);

        $sent = $this->purchase($this->employee, 'مسودة');
        $this->actingAs($me)->post("/purchase/{$sent->id}/act", ['do' => 'submit'])->assertRedirect();
        $this->post("/purchase/{$sent->id}/act", ['do' => 'approve'])->assertForbidden();
        $this->assertSame('بانتظار الاعتماد', $sent->fresh()->status);

        foreach ([$mine, $sent] as $p) {
            $this->actingAs($other)->post("/purchase/{$p->id}/act", ['do' => 'approve'])->assertRedirect();
            $this->assertSame('معتمد', $p->fresh()->status);
        }
        $this->assertSame(0, $this->exceptions());

        $own = $this->purchase($this->owner);
        $this->actingAs($this->owner)->post("/purchase/{$own->id}/act", ['do' => 'approve'])->assertRedirect();
        $this->assertSame(1, $this->exceptions());
    }

    /** الأبوابُ العامّة: النموذجُ والكانبانُ والجملةُ لا تكتب «معتمد» ولا تقفز فوقه */
    public function test_generic_doors_do_not_write_the_purchase_decision(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        $p = $this->purchase($this->employee);

        foreach (['معتمد', 'أُرسل للمورد', 'مستلم'] as $to) {
            $this->actingAs($this->employee)->post("/m/purchases/{$p->id}/status", ['status' => $to])->assertForbidden();
            $this->post('/m/purchases/bulk', ['do' => 'status', 'status' => $to, 'ids' => [$p->id]]);
            $this->put("/m/purchases/{$p->id}", ['no' => $p->doc_no, 'status' => $to]);
            $this->assertSame('بانتظار الاعتماد', $p->fresh()->status, "كُتبت «{$to}» من بابٍ عامّ بلا اعتماد");
        }
        $mine = $this->purchase($me);
        $this->actingAs($me)->post("/m/purchases/{$mine->id}/status", ['status' => 'معتمد'])->assertForbidden();

        $this->post("/m/purchases/{$p->id}/status", ['status' => 'معتمد'])->assertOk();
        $this->assertSame('معتمد', $p->fresh()->status);
        // وما بعد الاعتماد حركةٌ لا قرار: يكملها محرّرُ المشتريات كما كان
        $this->actingAs($this->employee)->post("/m/purchases/{$p->id}/status", ['status' => 'أُرسل للمورد'])->assertOk();
    }

    // ── الرواتب ──

    public function test_payroll_is_not_approved_by_who_prepared_it(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        $other = $this->approver('other@test.local');
        Employee::create(['name' => 'موظف', 'status' => 'نشط', 'salary' => 800]);
        $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-07', 'status' => 'مسودة']);

        $this->actingAs($me)->post("/payroll/{$run->id}/act", ['do' => 'generate'])->assertRedirect();
        $this->post("/payroll/{$run->id}/act", ['do' => 'approve'])->assertForbidden();
        $this->get("/m/payroll/{$run->id}")->assertOk()->assertDontSee('name="do" value="approve"', false);
        $this->post("/m/payroll/{$run->id}/status", ['status' => 'معتمد'])->assertForbidden();
        $this->post("/m/payroll/{$run->id}/status", ['status' => 'مدفوع'])->assertForbidden();
        $this->assertSame('مسودة', $run->fresh()->status);

        $this->actingAs($other)->post("/payroll/{$run->id}/act", ['do' => 'approve'])->assertRedirect();
        $this->assertSame('معتمد', $run->fresh()->status);
        $this->assertSame(0, $this->exceptions());
    }

    public function test_adjusting_the_lines_makes_you_an_author_and_the_owner_is_recorded(): void
    {
        $this->seedCore();
        $me = $this->approver('me@test.local');
        Employee::create(['name' => 'موظف', 'status' => 'نشط', 'salary' => 800]);
        $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-07', 'status' => 'مسودة']);
        $this->actingAs($this->owner)->post("/payroll/{$run->id}/act", ['do' => 'generate']);
        $line = DB::table('payroll_lines')->where('run_id', $run->id)->value('id');
        $this->actingAs($me)->post("/payroll/{$run->id}/act", ['do' => 'adjust', 'ot' => [$line => 50]])->assertRedirect();
        $this->post("/payroll/{$run->id}/act", ['do' => 'approve'])->assertForbidden();

        $this->actingAs($this->owner)->post("/payroll/{$run->id}/act", ['do' => 'approve'])->assertRedirect();
        $this->assertSame('معتمد', $run->fresh()->status);
        $this->assertSame(1, $this->exceptions(), 'المالكُ أعدّ المسيّر واعتمده — استثناءٌ يُسجَّل');
    }

    // ── اقتراحاتُ الذكاء ──

    private function proposal(Task $t): AiProposal
    {
        return AiProposal::create(['kind' => 'task_progress', 'module' => 'tasks', 'record_id' => $t->id,
            'field' => 'progress', 'current_value' => (string) $t->progress, 'proposed_value' => '80',
            'rationale' => 'سبب', 'evidence' => [], 'confidence' => 80, 'source' => 'test', 'status' => 'open',
            'expires_at' => now()->addDay()]);
    }

    public function test_a_proposal_is_decided_by_a_person_only(): void
    {
        $this->seedCore();
        $t = $this->task();
        $t->update(['progress' => 40]);
        $p = $this->proposal($t->fresh());
        $ai = (new User(['name' => 'خدمة الذكاء', 'status' => 'نشط']))->setRelation('role', $this->owner->role);

        $this->assertFalse(ProposalService::apply($ai, $p)['ok']);
        $this->assertFalse(ProposalService::reject($ai, $p)['ok']);
        $this->assertSame('open', $p->fresh()->status);
        $this->assertEquals(40, (float) $t->fresh()->progress);
    }

    /** نسختان في الذاكرة لاقتراحٍ واحد: رفضُ القديمة لا يمحو أنّه طُبِّق */
    public function test_a_late_reject_does_not_overwrite_an_applied_proposal(): void
    {
        $this->seedCore();
        $t = $this->task();
        $t->update(['progress' => 40]);
        $p = $this->proposal($t->fresh());
        $stale = AiProposal::find($p->id);

        $this->actingAs($this->owner);
        $this->assertTrue(ProposalService::apply($this->owner, $p)['ok']);
        $this->assertFalse(ProposalService::reject($this->owner, $stale)['ok']);
        $this->assertSame('applied', $p->fresh()->status);
    }

    /** وحدةٌ تعديلُها يمرّ بالموافقات لا يُلتفّ عليها بزرّ «طبّق الاقتراح» */
    public function test_a_proposal_does_not_bypass_the_approval_queue(): void
    {
        $this->seedCore();
        $this->hubSetting('approval.rules', 'tasks:e');
        $t = $this->task();
        $t->update(['progress' => 40]);
        $p = $this->proposal($t->fresh());

        $this->actingAs($this->employee);
        $this->assertFalse(ProposalService::apply($this->employee, $p)['ok']);
        $this->assertEquals(40, (float) $t->fresh()->progress);
        $this->assertTrue(ProposalService::apply($this->owner, $p)['ok']);
    }
}
