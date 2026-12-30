<?php

namespace Tests\Feature\Mobile;

use App\Models\Approval;
use App\Models\ApprovalEvent;
use App\Models\User;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** ما تعرضه صفحةُ الطلب في الويب يصل الجوال: ما سيتغيّر وبصمتُه، والسحبُ والاسترجاع — والتطبيقُ الأقدمُ كما كان. */
class MobileApprovalContentTest extends TestCase
{
    use InteractsWithMobileAuth, MakesApprovals;

    private const URL = '/api/mobile/v1/approvals/';

    private int $n = 0;

    private function as(User $u): self
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($this->bearer($this->mobileLogin($u, 'inst-ap4-' . ++$this->n . '-000000')['access_token']));
    }

    public function test_the_approver_reads_what_will_change_and_decides_that(): void
    {
        $this->seedCore();
        $t = $this->aTask(['description' => 'قديمٌ 918273']);
        $ap = $this->protectedEdit($this->employee, $t, ['title' => 'عنوانٌ جديد', 'desc' => 'مطلوبٌ 645546'], ['title', 'desc']);
        $boss = $this->approver('boss@test.local', ['field_rules' => ['tasks' => ['desc' => 'hide']]]);

        $r = $this->as($boss)->getJson(self::URL . $ap->id)->assertOk();
        $card = $r->json('data.approval');
        $this->assertSame([['key' => 'title', 'label' => 'عنوان المهمة', 'current' => 'مهمة', 'requested' => 'عنوانٌ جديد', 'applies' => true, 'why' => null]], $card['changes']);
        $this->assertSame(1, $card['hidden_changes']);
        $this->assertStringNotContainsString('918273', $r->getContent());
        $this->assertStringNotContainsString('645546', $r->getContent());
        $this->assertTrue($card['can_decide']);
        $this->assertFalse($card['can_withdraw']);

        // تغيّر الطلبُ بعد قراءته: لا يُحسم، والسببُ بمفتاحٍ يقرؤه التطبيق
        $this->actingAs($this->owner);
        $ap->fresh()->forceFill(['reason' => 'سببٌ آخر'])->save();
        $this->as($boss)->postJson(self::URL . $ap->id . '/approve', ['seen_digest' => $card['content_digest']])
            ->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT')->assertJsonPath('details.reason', 'digest_mismatch');
        $this->assertSame('معلّق', $ap->fresh()->status);

        $now = $this->getJson(self::URL . $ap->id)->json('data.approval.content_digest');
        $this->postJson(self::URL . $ap->id . '/approve', ['seen_digest' => $now])->assertOk()->assertJsonPath('data.code', 'approved');
        $this->assertSame('عنوانٌ جديد', $t->fresh()->title);
        $e = ApprovalEvent::where('approval_id', $ap->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(['approved', 'mobile', $now, (string) $boss->id], [$e->action, $e->surface, $e->seen_digest, $e->actor_id]);
        // ومن حسمه يُقال له لماذا لا يُسترجع
        $after = $this->getJson(self::URL . $ap->id)->json('data.approval');
        $this->assertFalse($after['can_take_back']);
        $this->assertStringContainsString('نُفّذ هذا الطلب', (string) $after['take_back_blocked']);
    }

    /** ما لن يُكتب باعتماده يُقال له قبل القرار ولماذا، وموعدٌ أُطفئت مهلتُه لا يُرسل */
    public function test_the_app_is_told_what_the_approval_will_not_write(): void
    {
        $this->seedCore();
        $this->hubSetting('approval.expire_days', '5');
        $buyer = $this->approver('buyer@test.local', ['field_rules' => ['purchases' => ['notes' => 'ro']]]);
        $this->actingAs($buyer);
        $po = \App\Models\Purchase::create(['doc_no' => 'PO-1', 'amount' => 90, 'status' => 'مسودة', 'supplier_id' => \App\Models\Supplier::create(['name' => 'مورّد'])->id]);
        $po->forceFill(['created_by' => $buyer->id])->saveQuietly();
        $this->actingAs($this->employee);
        $ap = \App\Support\Platform\ApprovalService::submit(hub_mod('purchases'), 'purchases', 'e', $po->fresh(),
            \Illuminate\Http\Request::create('/', 'POST', ['no' => 'PO-2', 'status' => 'معتمد', 'notes' => 'عاجل']));

        $rows = fn (User $u) => collect($this->as($u)->getJson(self::URL . $ap->id)->assertOk()->json('data.approval.changes'))->mapWithKeys(fn ($c) => [$c['key'] => [$c['applies'], $c['why']]])->all();
        $his = $rows($buyer);
        $this->assertSame([true, null], $his['no']);
        $this->assertSame([false, 'قرارٌ ليس لك في هذا السجل، فلا يُكتب باعتمادك'], $his['status']);
        $this->assertSame([false, 'لا تملك كتابتَه، فلا يُكتب باعتمادك'], $his['notes']);
        foreach ($rows($this->owner) as $key => $c) $this->assertSame([true, null], $c, $key);

        $this->assertNotNull($this->as($buyer)->getJson(self::URL . $ap->id)->json('data.approval.expires_at'));
        $this->hubSetting('approval.expire_days', '0');
        $this->assertNull($this->as($buyer)->getJson(self::URL . $ap->id)->json('data.approval.expires_at'));
    }

    public function test_an_older_app_without_the_digest_still_decides(): void
    {
        $this->seedCore();
        $ap = $this->workRequest($this->employee, $boss = $this->approver('boss@test.local'));
        $this->as($boss)->postJson(self::URL . $ap->id . '/approve')->assertOk()->assertJsonPath('data.approval.status', 'معتمد');
    }

    public function test_the_author_follows_and_withdraws_from_the_app(): void
    {
        $this->seedCore();
        $ap = $this->workRequest($this->employee, $boss = $this->approver('boss@test.local'));
        $this->workRequest($this->owner, $boss, ['title' => 'لغيرها']);

        // ليست معتمِدة: طابورُها فارغٌ كما كان، وطلباتُها هي بـmine
        $this->as($this->employee)->getJson('/api/mobile/v1/approvals')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/mobile/v1/approvals?mine=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $ap->id);
        $this->assertTrue($this->getJson(self::URL . $ap->id)->json('data.approval.can_withdraw'));

        $this->as($boss)->postJson(self::URL . $ap->id . '/withdraw')->assertStatus(403)->assertJsonPath('details.reason', 'not_yours');
        $key = ['Idempotency-Key' => 'wd-1'];
        $me = $this->as($this->employee);
        $me->postJson(self::URL . $ap->id . '/withdraw', ['note' => 'لا حاجة'], $key)->assertOk()->assertJsonPath('data.code', 'withdrawn');
        $me->postJson(self::URL . $ap->id . '/withdraw', ['note' => 'لا حاجة'], $key)->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame(1, ApprovalEvent::where('approval_id', $ap->id)->where('action', 'withdrawn')->count());
        $closed = $this->getJson(self::URL . $ap->id)->json('data.approval.closed');
        $this->assertSame('withdrawn', $closed['as']);
        $this->assertSame('لا حاجة', $closed['note']);
        $this->as($boss)->postJson(self::URL . $ap->id . '/approve')->assertStatus(422)->assertJsonPath('details.reason', 'closed');
    }

    public function test_a_decision_is_taken_back_from_the_app_with_a_reason(): void
    {
        $this->seedCore();
        $ap = $this->workRequest($this->employee, $boss = $this->approver('boss@test.local'));
        $b = $this->as($boss);
        $b->postJson(self::URL . $ap->id . '/approve')->assertOk();
        $this->assertTrue($b->getJson(self::URL . $ap->id)->json('data.approval.can_take_back'));
        $b->postJson(self::URL . $ap->id . '/take-back')->assertStatus(422)->assertJsonPath('details.reason', 'reason_required');
        $this->assertSame('معتمد', $ap->fresh()->status);
        $b->postJson(self::URL . $ap->id . '/take-back', ['reason' => 'المبلغُ خطأ'])->assertOk()->assertJsonPath('data.approval.status', 'معلّق');
        $this->as($this->employee)->postJson(self::URL . $ap->id . '/take-back', ['reason' => 'أنا'])->assertStatus(422);
    }

    public function test_a_protected_write_says_what_it_replaced(): void
    {
        $this->seedCore();
        $this->hubSetting('approval.rules', 'tasks:e');
        $t = $this->aTask();
        $me = $this->as($this->employee);
        $first = $me->patchJson('/api/mobile/v1/tasks/' . $t->id, ['title' => 'أوّل'])->assertStatus(202)->assertJsonMissingPath('details.replaced')->json('details.approval.id');
        $me->patchJson('/api/mobile/v1/tasks/' . $t->id, ['desc' => 'تفصيل'])->assertStatus(202)
            ->assertJsonPath('details.replaced.id', $first)->assertJsonPath('details.replaced.dropped.0', 'عنوان المهمة');
        $this->assertSame(1, Approval::where('record_id', $t->id)->where('status', 'معلّق')->count());
    }

    public function test_an_expired_request_says_so(): void
    {
        $this->seedCore();
        $this->hubSetting('approval.expire_days', '1');
        $ap = $this->workRequest($this->employee, $boss = $this->approver('boss@test.local'));
        $this->assertNotNull($this->as($boss)->getJson(self::URL . $ap->id)->assertJsonPath('data.approval.can_decide', true)->json('data.approval.expires_at'));
        $this->travelTo($ap->expires_at->copy()->addMinute());
        $b = $this->as($boss);
        $b->getJson('/api/mobile/v1/approvals')->assertOk()->assertJsonCount(0, 'data');
        $b->getJson(self::URL . $ap->id)->assertJsonPath('data.approval.can_decide', false);
        $b->postJson(self::URL . $ap->id . '/approve')->assertStatus(422)->assertJsonPath('details.reason', 'expired');
    }
}
