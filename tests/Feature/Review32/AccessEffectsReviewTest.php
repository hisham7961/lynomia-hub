<?php

namespace Tests\Feature\Review32;

use App\Models\Approval;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Incident;
use App\Models\Project;
use App\Models\Role;
use App\Models\SignRequest;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** مراجعةٌ مستقلّة لسؤال الأثر: أيُردّ عملٌ معتادٌ لمن تحدّه شركاتُه، وأيبقى بابٌ يكتب في شركةٍ ليست له؟ */
class AccessEffectsReviewTest extends TestCase
{
    private const ALL = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'approve' => 1];

    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    /** @param list<string> $modules */
    private function person(array $modules): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1, 'approve' => 1], 'matrix' => array_fill_keys($modules, self::ALL)]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    private function projectOfB(?string $client = null): Project
    {
        return Project::create(['name' => 'مشروع', 'company_id' => $this->b->id, 'client_id' => $client, 'budget' => 1]);
    }

    /** ما أُعلن بلا مالكٍ (`null_is_unowned`) تعرضه قائمتُه وتفتح صفحتُه: فيُكتب عليه كما كان */
    private function unowned(string $module, \Closure $make, string $to): void
    {
        $u = $this->person([$module]);
        $m = $make();
        DB::table($m->getTable())->where('id', $m->id)->update(['company_id' => null]);
        $this->actingAs($u)->get(route('m.show', [$module, $m->id]))->assertOk();
        $r = $this->post(route('m.status', [$module, $m->id]), ['status' => $to]);
        $this->assertSame($to, (string) $m->fresh()->{hub_status_col($module)}, 'يراه ولا يكتبه: ' . $r->getStatusCode() . ' ' . $r->exception?->getMessage());
    }

    public function test_a_ticket_without_a_company_is_still_answered(): void
    {
        $this->unowned('tickets', fn () => Ticket::create(['subject' => 'تذكرة', 'status' => 'جديدة', 'project_id' => $this->projectOfB()->id]), 'قيد المعالجة');
    }

    public function test_a_task_without_a_company_is_still_worked_on(): void
    {
        $this->unowned('tasks', fn () => Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'project_id' => $this->projectOfB()->id]), 'قيد التنفيذ');
    }

    public function test_a_client_without_a_company_is_still_edited(): void
    {
        $u = $this->person(['clients']);
        $c = Client::create(['name' => 'عميل', 'stage' => 'محتمل']);
        $this->projectOfB($c->id);
        $this->actingAs($u)->get(route('m.show', ['clients', $c->id]))->assertOk();
        $this->assertNull($c->fresh()->company_id);
        $c->fresh()->forceFill(['next_step' => 'اتصال'])->save();
        $this->assertSame('اتصال', $c->fresh()->next_step);
    }

    private function signing(string $code = 'V-REV32', string $t = 't'): array
    {
        $c = Contract::create(['title' => 'عقد', 'type' => 'خدمات', 'status' => 'قيد التوقيع', 'company_id' => $this->b->id]);
        $s = SignRequest::create(['title' => 'عقد', 'body' => 'نص', 'pass' => Hash::make('Secret1234'), 'token' => str_repeat($t, 40), 'verify_code' => $code,
            'status' => 'بانتظار التوقيع', 'contract_id' => $c->id, 'opts' => ['decline' => true]]);

        return [$c, $s];
    }

    /** الرابطُ العامُّ يخوّله رمزُه، لا من في الجلسة: موظّفٌ يوقّع وثيقةً أُرسلت إليه وهو داخل */
    public function test_a_public_link_signs_whoever_is_signed_in(): void
    {
        [$c, $s] = $this->signing();
        $r = $this->actingAs($this->person(['tasks']))->withSession(["sign.ok.{$s->token}" => true])
            ->post(route('sign.sign', $s->token), ['signer_name' => 'شخص', 'signature' => 'data:image/png;base64,' . str_repeat('A', 200)]);
        $this->assertSame(['وُقّع', 'ساري'], [$s->fresh()->status, $c->fresh()->status], 'نصفُ أثر، والردّ ' . $r->getStatusCode());
    }

    public function test_declining_by_a_public_link_leaves_no_half(): void
    {
        [$c, $s] = $this->signing();
        $r = $this->actingAs($this->person(['tasks']))->withSession(["sign.ok.{$s->token}" => true])
            ->post(route('sign.decline', $s->token), ['reason' => 'لا يناسب']);
        $this->assertSame(['رُفض', 'مسودة'], [$s->fresh()->status, $c->fresh()->status], 'نصفُ أثر، والردّ ' . $r->getStatusCode());
    }

    public function test_the_same_link_signs_with_nobody_signed_in(): void
    {
        [$c, $s] = $this->signing('V-REV32-0', 'z');
        $this->withSession(["sign.ok.{$s->token}" => true])
            ->post(route('sign.sign', $s->token), ['signer_name' => 'شخص', 'signature' => 'data:image/png;base64,' . str_repeat('A', 200)]);
        $this->assertSame('وُقّع', $s->fresh()->status);
        $this->assertNotSame('قيد التوقيع', $c->fresh()->status);
        [$c, $s] = $this->signing();
        $this->withSession(["sign.ok.{$s->token}" => true])->post(route('sign.decline', $s->token), ['reason' => 'لا يناسب']);
        $this->assertSame(['رُفض', 'مسودة'], [$s->fresh()->status, $c->fresh()->status]);
    }

    public function test_a_new_record_is_not_opened_in_another_company_through_its_project(): void
    {
        $u = $this->person(['incidents', 'projects']);
        $p = $this->projectOfB();
        $this->actingAs($u)->post(route('m.store', 'incidents'), ['title' => 'حادثةٌ له', 'severity' => 'متوسط', 'status' => 'مفتوح',
            'projectId' => Project::create(['name' => 'مشروعي', 'company_id' => $this->a->id])->id])->assertSessionHasNoErrors();
        $this->assertSame(1, Incident::count());
        $this->post(route('m.store', 'incidents'), ['title' => 'حادثة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'projectId' => $p->id, 'startedAt' => now()->toDateTimeString()]);
        $this->assertSame(0, Incident::where('project_id', $p->id)->count(), 'أُنشئت حادثةٌ في شركةٍ ليست له');
    }

    public function test_a_record_is_not_moved_to_another_company_through_its_project(): void
    {
        $u = $this->person(['incidents', 'projects']);
        $p = $this->projectOfB();
        $mine = Project::create(['name' => 'مشروعي', 'company_id' => $this->a->id]);
        $i = Incident::create(['title' => 'حادثة', 'severity' => 'متوسط', 'status' => 'مفتوح', 'project_id' => $mine->id, 'started_at' => now()]);
        $r = $this->actingAs($u)->put(route('m.update', ['incidents', $i->id]), ['title' => 'حادثة', 'severity' => $i->severity, 'status' => $i->status, 'projectId' => $p->id, 'startedAt' => now()->toDateTimeString()]);
        $this->assertSame($mine->id, $i->fresh()->project_id, 'نُقلت إلى شركةٍ ليست له: ' . $r->getStatusCode());
    }

    /** من له الاعتمادُ يحسم طلباً في شركته، ومحدودُ الشركة لا يُردّ عن سجلّه */
    public function test_an_approver_still_decides_in_their_own_company(): void
    {
        $u = $this->person(['approvals', 'tasks']);
        $t = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'company_id' => $this->a->id]);
        $a = Approval::create(['title' => 'طلب', 'type' => 'تعديل', 'status' => 'معلّق', 'mod' => 'tasks', 'record_id' => $t->id, 'op' => 'e', 'payload' => ['status' => 'قيد التنفيذ'],
            'approver_id' => $u->id, 'requested_by' => $this->owner->id]);
        $this->actingAs($u);
        $res = \App\Support\Platform\ApprovalService::decide($a->id, 'reject', $u, ['note' => 'لا']);
        $this->assertTrue($res->decided(), $res->code . ' ' . $res->reason . ' ' . $res->message);
        $this->assertNotNull($a->fresh()->decided_at);
    }
}
