<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\HubNotification;
use App\Models\Role;
use App\Models\User;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **صاحبُ الطلب يبلغه قرارُه أيّاً كان الباب.** ما يُكتب من نموذج «الموافقات» صاحبُه في `created_by` وحدَه، وكان من يُبلَّغ
 * ومن تُفتح له صفحتُه في الجوال يُقرأ من `requested_by`: فلا يبلغه القرارُ ويُقال للمعتمِد «وأُبلغ الطالب».
 */
class ApprovalRequesterToldTest extends TestCase
{
    use InteractsWithMobileAuth;

    private User $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $role = Role::create(['name' => 'كاتبُ طلبات', 'scope' => 'all', 'matrix' => ['approvals' => ['v' => 1, 'a' => 1, 'e' => 1]]]);
        $this->writer = User::create(['name' => 'كاتبُ الطلب', 'email' => 'writer@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** كما يحفظه النموذجُ في الويب */
    private function written(User $by, string $title): Approval
    {
        $this->actingAs($by)->post(route('m.store', 'approvals'), ['title' => $title, 'type' => 'مصروف', 'amount' => 1500,
            'reason' => 'الطابعةُ الحالية تعطّلت', 'approverId' => $this->owner->id])->assertSessionHasNoErrors();
        $a = Approval::query()->where('title', $title)->orderBy('id')->firstOrFail();
        $this->assertSame([null, (string) $by->id], [$a->requested_by, (string) $a->created_by], 'المقدّمة: النموذجُ يكتب صاحبَه في created_by وحدَه');

        return $a;
    }

    /** @return list<string> */
    private function told(User $u, Approval $a): array
    {
        return HubNotification::where('user_id', $u->id)->where('record_id', $a->id)->where('kind', 'approval')->orderBy('id')->pluck('text')->all();
    }

    public function test_the_decision_reaches_who_wrote_the_request(): void
    {
        $yes = $this->written($this->writer, 'شراءُ طابعة');
        $this->actingAs($this->owner)->post(route('approvals.approve', $yes->id))->assertSessionHas('ok', 'اعتُمد الطلب وأُبلغ الطالب');
        $this->assertCount(1, $this->told($this->writer, $yes));
        $this->assertStringContainsString('اعتُمد طلبك: شراءُ طابعة', $this->told($this->writer, $yes)[0]);

        $no = $this->written($this->writer, 'شراءُ شاشة');
        $this->actingAs($this->owner)->post(route('approvals.reject', $no->id), ['note' => 'لا ميزانية'])->assertSessionHas('ok', 'رُفضت العملية وأُبلغ الطالب');
        $this->assertStringContainsString('لا ميزانية', $this->told($this->writer, $no)[0] ?? 'لم يبلغه شيء');
    }

    /** ومن حسم طلبَ نفسه لا يُقال له إنّ أحداً أُبلغ */
    public function test_nobody_is_said_to_be_told_when_nobody_is(): void
    {
        $a = $this->written($this->owner, 'اشتراكُ المجلة');
        $this->post(route('approvals.approve', $a->id))->assertSessionHas('ok', 'اعتُمد الطلب');
        $this->assertSame([], $this->told($this->owner, $a));
    }

    public function test_the_writer_opens_their_request_on_the_phone_and_others_do_not(): void
    {
        $a = $this->written($this->writer, 'شراءُ طابعة');
        $this->withHeaders($this->bearer($this->mobileLogin($this->writer)['access_token']))->getJson('/api/mobile/v1/approvals/' . $a->id)
            ->assertOk()->assertJsonPath('data.approval.requested_by', (string) $this->writer->id);
        $this->withHeaders($this->bearer($this->mobileLogin($this->employee)['access_token']))->getJson('/api/mobile/v1/approvals/' . $a->id)->assertForbidden();
    }

    /** ومن طُلب باسمه هو صاحبُه وإن كتبه غيرُه */
    public function test_who_it_was_requested_for_comes_before_who_wrote_it(): void
    {
        $a = Approval::create(['title' => 'سلفة', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $this->writer->id, 'approver_id' => $this->owner->id]);
        $a->forceFill(['created_by' => $this->employee->id])->saveQuietly();
        $this->actingAs($this->owner)->post(route('approvals.approve', $a->id));
        $this->assertCount(1, $this->told($this->writer, $a));
        $this->assertSame([], $this->told($this->employee, $a));
    }
}
