<?php

namespace Tests\Feature\Law;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Document;
use App\Models\GovernanceAct;
use App\Models\HubNotification;
use App\Models\LegalDividendPayment;
use App\Models\User;
use App\Support\Collaboration\Inbox;
use App\Support\Law\ActDesk;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** المحضرُ يعتمده من لم يطلبه ولم يكتب فيه، على ما قرأه هو وورقتِه، ومن صفحته وحدَها */
class ActApprovalTest extends TestCase
{
    use LawFixture;

    private GovernanceAct $act;

    private User $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->actingAs($this->writer = $this->secretary());
        $this->act = $this->minutes(['title' => 'محضرٌ لم يُعلن']);
    }

    /** @param array<string, mixed> $in */
    private function press(User $u, string $do, array $in = [], bool $sure = true)
    {
        if (in_array($do, ['ask', 'cancel'], true)) $this->travel(1)->minutes();   // لكلِّ طلبٍ وقتُه

        return ($sure ? $this->confirmed($u) : $this->actingAs($u)->withSession(['stepup.ok_until' => null]))->from(route('m.show', ['acts', $this->act->id]))
            ->post(route('law.minute', $this->act->id), $in + ['do' => $do] + ($do === 'approve' ? ['seen' => ActDesk::seen($this->act->fresh())] : []));
    }

    private function state(): string
    {
        return (string) $this->act->fresh()->status;
    }

    private function request(): Approval
    {
        return Approval::where('mod', 'acts')->where('record_id', $this->act->id)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
    }

    public function test_nothing_is_asked_for_until_the_minutes_are_whole(): void
    {
        $lacks = fn (array $a) => array_keys(ActDesk::lacks(new GovernanceAct($a + ['kind' => 'أخرى', 'body' => 'الشركاء', 'decided_on' => '2027-03-01', 'resolution' => 'x', 'document_id' => $this->act->document_id])));
        $this->assertSame([], $lacks([]));
        foreach (['decidedOn' => ['decided_on' => null], 'body' => ['body' => null], 'resolution' => ['resolution' => ' '], 'documentId' => ['document_id' => null], 'amount' => ['kind' => GovernanceAct::DIVIDEND], 'kind' => ['kind' => null]] as $field => $a) $this->assertSame([$field], $lacks($a), $field);
        $this->assertSame(['decidedOn'], $lacks(['decided_on' => '2027-03-11']));
        $this->assertSame([], $lacks(['decided_on' => '2027-03-10']));
        // ورقةٌ بلا ملفّ، أو ملغاة، أو محذوفة
        $this->assertSame(['documentId'], $lacks(['document_id' => $this->signed(['att_id' => null])->id]));
        $this->assertSame([], $lacks(['document_id' => $this->signed(['att_id' => null, 'link' => 'https://files.example/14.pdf'])->id]));
        $this->assertSame(['documentId'], $lacks(['document_id' => $this->signed(['doc_status' => 'ملغى'])->id]));
        ($d = $this->signed())->delete();
        $this->assertSame(['documentId'], $lacks(['document_id' => $d->id]));
        $held = $this->signed(['att_id' => null]);
        Attachment::create(['module' => 'files', 'record_id' => $held->id, 'path' => 'hub/x.pdf', 'original_name' => 'x.pdf', 'checksum' => 'aa']);
        $this->assertSame([], $lacks(['document_id' => $held->id]));
        // والصفحةُ تقول ما ينقص، والطلبُ يُردّ
        $this->act->update(['body' => null, 'resolution' => null]);
        $this->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('ينقصه ليُعتمد')->assertSee('نصُّ القرار')->assertSee('#f-resolution', false)->assertDontSee('اطلب اعتمادَه');
        $this->press($this->writer, 'ask')->assertSessionHasErrors('do');
        $this->assertSame(0, Approval::count());
    }

    public function test_someone_else_approves_what_they_read(): void
    {
        $this->press($this->writer, 'ask', sure: false)->assertSessionHasNoErrors()->assertRedirect(route('m.show', ['acts', $this->act->id]) . '#state');
        $this->press($this->writer, 'ask')->assertSessionHasErrors('do');
        $this->assertSame([1, 'مسودة'], [Approval::count(), $this->state()]);
        $by = $this->approver();
        $this->actingAs($by)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('ينتظر من يعتمده')->assertSee('طلبه ' . $this->writer->name)->assertSee('اعتمده')->assertSee('محضرٌ موقَّع');
        $this->press($by, 'approve')->assertSessionHasNoErrors();
        $a = $this->act->fresh();
        $this->assertSame([GovernanceAct::APPROVED, (string) $by->id, ActDesk::paper($a)['print'], true], [$a->status, $a->approved_by, $a->approved_paper, $a->approved_at->isToday()]);
        $this->assertSame(['معتمد', (string) $by->id], [$this->request()->status, $this->request()->decided_by]);
        $this->assertSame(1, HubNotification::where('user_id', $this->writer->id)->where('text', 'like', 'اعتُمد ونُفّذ طلبك%')->count());
        $this->actingAs($this->writer)->get(route('m.show', ['acts', $a->id]))->assertOk()->assertSee('اعتمده ' . $by->name . ' في <bdi>2027-03-10</bdi>.', false)->assertDontSee('اطلب اعتمادَه');
    }

    /** عيبٌ في الأساس: تنفيذُ الموافقة على الحال كان يمسح الحقولَ المخصصة لأنها لم تُذكر فيها */
    public function test_the_approval_writes_the_state_and_nothing_else(): void
    {
        $this->hubSetting('custom.fields', (string) json_encode(['acts' => [['key' => 'cf_seal', 'label' => 'رقمُ الختم', 'type' => 'text']], 'cases' => [['key' => 'cf_file', 'label' => 'رقمُ الملف', 'type' => 'text']]]));
        $this->act->update(['custom' => ['cf_seal' => 'خ-77']]);
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        $this->press($this->approver(), 'approve')->assertSessionHasNoErrors();
        $this->assertSame(['معتمد', 'خ-77'], [$this->state(), $this->act->fresh()->custom['cf_seal'] ?? null]);
        // ومثلُه تعديلُ غيرها حين يمرّ بالموافقات ولا يذكرها
        $c = $this->lawsuit(['custom' => ['cf_file' => 'م-9']]);
        $this->hubSetting('approval.rules', 'cases:e');
        $this->actingAs($this->person(['v' => 1], null, ['matrix' => ['cases' => ['v' => 1, 'e' => 1]]]))->put(route('m.update', ['cases', $c->id]), ['title' => 'نزاعُ التوريد', 'companyId' => $this->co->id, 'kind' => 'نزاع', 'status' => 'قيد النظر', '_version' => $c->version])->assertSessionHasNoErrors();
        $p = Approval::where('mod', 'cases')->firstOrFail();
        $this->confirmed($this->owner)->post(route('approvals.approve', $p->id), ['seen' => $p->version])->assertSessionHasNoErrors();
        $this->assertSame(['نزاعُ التوريد', 'م-9'], [$c->fresh()->title, $c->fresh()->custom['cf_file'] ?? null]);
    }

    public function test_who_wrote_or_asked_or_cannot_read_it_all_does_not_approve(): void
    {
        $by = $this->approver();
        // كتب فيه ولو سطراً
        $this->actingAs($by);
        $this->act->fresh()->update(['notes' => 'عُدّل بعد القراءة']);
        $this->press($this->writer, 'ask');
        $this->press($by, 'approve')->assertForbidden();
        $this->actingAs($by)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('كتبتَ في هذا المحضر، فيعتمده غيرُك')->assertDontSee('value="approve"', false);
        // ومن طلب، ولو حمل إذنَ الاعتماد
        $asks = $this->approver();
        $b = $this->minutes(['minute_no' => '20']);
        [$first, $this->act] = [$this->act, $b];
        $this->press($asks, 'ask')->assertSessionHasNoErrors();
        $this->press($asks, 'approve')->assertForbidden();
        $this->press($asks, 'reject', ['note' => 'لا'])->assertForbidden();
        $this->act = $first;
        // ومن لا يحمل إذنَه، ومن حُجب عنه حقلٌ منه، ومن لا يفتح ورقتَه، ومن قُصر دورُه عن الحال
        $keys = ['v' => 1, 'e' => 1, 'approve' => 1, 'fieldsec' => 1];
        foreach ([$this->secretary(), $this->secretary(['approve' => 1] + $keys, null, ['field_rules' => ['acts' => ['resolution' => 'hide']]]), $this->secretary($keys, null, ['field_rules' => ['acts' => ['documentId' => 'hide']]]),
            $this->secretary($keys, null, ['matrix' => ['files' => []]]), $this->secretary($keys, null, ['field_rules' => ['acts' => ['status' => 'ro']]])] as $i => $u) {
            $this->press($u, 'approve')->assertForbidden();
            $this->assertSame('مسودة', $this->state(), "من $i");
        }
        $this->press($this->secretary(['v' => 1]), 'reject', ['note' => 'لا'])->assertForbidden();
        // والمبلغُ المحجوبُ لا يمنع محضراً لا يوزّع أرباحاً
        $this->press($this->secretary(['v' => 1, 'e' => 1, 'approve' => 1]), 'approve')->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $this->state());
    }

    public function test_a_dividend_is_approved_by_who_sees_its_amount(): void
    {
        $this->act->update(['kind' => GovernanceAct::DIVIDEND, 'amount' => '5000', 'currency' => 'د.ك']);
        $blind = $this->secretary(['v' => 1, 'e' => 1, 'approve' => 1]);
        $this->press($blind, 'ask')->assertForbidden();
        $this->actingAs($blind)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('في المحضر ما لا يظهر لحسابك');
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        $this->press($blind, 'approve')->assertForbidden();
        $this->press($this->approver(), 'approve')->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $this->state());
    }

    public function test_identity_is_asked_after_the_right_and_before_the_write(): void
    {
        $this->press($this->writer, 'ask', sure: false)->assertSessionHasNoErrors();
        $by = $this->approver();
        $this->press($this->writer, 'approve', sure: false)->assertForbidden();
        $asked = $this->press($by, 'approve', sure: false);
        $this->assertStringStartsWith(route('stepup.show'), (string) $asked->headers->get('Location'));
        $this->assertStringContainsString(urlencode(route('m.show', ['acts', $this->act->id], false)), (string) $asked->headers->get('Location'));
        $this->assertSame(['مسودة', null], [$this->state(), $this->request()->decided_at]);
        // والردُّ لا يسأل
        $this->press($by, 'reject', ['note' => 'اذكر من حضر'], sure: false)->assertSessionHasNoErrors();
        $this->assertSame('مرفوض', $this->request()->status);
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        $this->press($by, 'approve')->assertSessionHasNoErrors();
        // والإلغاءُ اعتمادٌ كغيره
        $this->press($this->writer, 'cancel', ['reason' => 'كُتب على شركةٍ أخرى خطأً'], sure: false)->assertSessionHasNoErrors();
        $this->assertStringStartsWith(route('stepup.show'), (string) $this->press($by, 'approve', sure: false)->headers->get('Location'));
        $this->assertSame('معتمد', $this->state());
    }

    public function test_a_change_after_the_request_or_after_the_page_voids_the_approval(): void
    {
        $by = $this->approver();
        $this->press($this->writer, 'ask');
        $seen = ActDesk::seen($this->act->fresh());
        // المحضرُ نفسُه
        $this->actingAs($this->writer);
        $this->act->fresh()->update(['resolution' => 'قرارٌ آخر']);
        $this->press($by, 'approve')->assertSessionHasErrors('do');
        $this->actingAs($by)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('تغيّر المحضرُ أو ورقتُه بعد الطلب')->assertDontSee('value="approve"', false);
        // يُطلب من جديد، فيُطوى الأول
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        $this->assertSame(['معلّق' => 1, 'ملغى' => 1], Approval::orderBy('status')->pluck('status')->countBy()->sortKeys()->all());
        $this->press($by, 'approve', ['seen' => $seen])->assertSessionHasErrors('do');
        $this->press($by, 'approve', ['seen' => ''])->assertSessionHasErrors('do');
        // وورقتُه: ملفٌّ آخر مكان ملفِّها، أو ملفٌّ أُضيف إليها، أو أُلغيت
        $this->actingAs($this->writer);
        Document::findOrFail($this->act->document_id)->update(['att_id' => 'hub/other.pdf']);
        $this->press($by, 'approve')->assertSessionHasErrors('do');
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        Attachment::create(['module' => 'files', 'record_id' => $this->act->document_id, 'path' => 'hub/more.pdf', 'original_name' => 'more.pdf', 'checksum' => 'bb']);
        $this->press($by, 'approve')->assertSessionHasErrors('do');
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        $this->assertSame('مسودة', $this->state());
        $this->press($by, 'approve')->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $this->state());
        // وبعد الاعتماد يُقال إن الورقةَ تغيّرت
        $this->actingAs($by)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertDontSee('ليست كما كانت');
        Document::findOrFail($this->act->document_id)->delete();
        $this->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('ورقتُه الموقعة ليست كما كانت حين اعتُمد: حُذفت من الملفات');
    }

    public function test_the_request_says_nothing_of_what_is_in_the_minutes_and_is_decided_on_their_page_only(): void
    {
        $by = $this->approver(['flags' => ['approve' => true], 'matrix' => ['approvals' => ['v' => 1]]]);
        // من يحمل رايةَ الاعتماد ولا يقرأ المحاضر لا يُشعر بها
        $other = $this->person(['v' => 1], null, ['flags' => ['approve' => true], 'matrix' => ['acts' => ['v' => 1, 'e' => 1, 'approve' => 1], 'approvals' => ['v' => 1, 'e' => 1]]]);
        $this->press($this->writer, 'ask');
        $p = $this->request();
        $this->assertStringNotContainsString('لم يُعلن', json_encode($p->getAttributes(), JSON_UNESCAPED_UNICODE));
        $this->assertSame([['status'], 'معتمد'], [array_keys($p->payload), $p->payload['status']]);
        $this->assertSame([1, 0], [HubNotification::where('user_id', $by->id)->where('record_id', $p->id)->count(), HubNotification::where('user_id', $other->id)->where('record_id', $p->id)->count()]);
        $this->assertStringNotContainsString('لم يُعلن', (string) HubNotification::where('record_id', $p->id)->orderBy('id')->pluck('text')->implode('|'));
        foreach ([$other, $by] as $u) {
            $page = $this->actingAs($u)->get(route('m.show', ['approvals', $p->id]));
            $page->assertDontSee('لم يُعلن')->assertDontSee(route('approvals.approve', $p->id));
        }
        $page->assertOk()->assertSee('يُحسم من صفحة السجلِّ نفسِه')->assertSee(route('m.show', ['acts', $this->act->id]));
        $named = User::findOrFail($p->approver_id);   // المالكُ أو المعتمِد: أوّلُهما في القائمة
        $this->assertContains($named->id, [$this->owner->id, $by->id]);
        $mine = array_values(array_filter(Inbox::items($named), fn (array $i) => $i['url'] === route('m.show', ['approvals', $p->id])));
        $this->assertSame([false], array_map(fn (array $i) => (bool) $i['act'], $mine));
        // ومن الجوال يُقرأ الطلبُ ولا يُحسم
        $this->phone($by);
        $this->assertSame([false, null], [$this->getJson('/api/mobile/v1/approvals/' . $p->id)->assertOk()->json('data.approval.can_decide'), $this->request()->decided_at]);
        // والبابُ العامّ يُردّ، ولو كان صاحبُه أهلاً لاعتماده، ولو كان المالك
        foreach ([$by, $this->owner] as $u) {
            $this->confirmed($u)->from(route('m.show', ['approvals', $p->id]))->post(route('approvals.approve', $p->id), ['seen' => $p->version])->assertSessionHasErrors('approval');
            $this->assertSame(['مسودة', null], [$this->state(), $this->request()->decided_at]);
        }
        $this->press($by, 'approve')->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $this->state());
    }

    /** معتمِدٌ كتب في المحضر: لا يُعلَّق الطلبُ في صندوق من لا يحسمه */
    public function test_the_request_waits_on_someone_who_may_decide_it(): void
    {
        $wrote = $this->approver(['flags' => ['approve' => true], 'matrix' => ['approvals' => ['v' => 1]]]);
        $this->actingAs($wrote);
        $this->act->fresh()->update(['attended' => 'الشريكان']);
        app()->instance('hub.approvers', [$wrote->id, $this->owner->id]);   // وهو أوّلُهم في القائمة
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        $this->assertSame($this->owner->id, $this->request()->approver_id);
    }

    /** ردُّ طلبٍ تبدّل بغيره لا يقع على الثاني: من ردّ الاعتمادَ لا يردّ الإلغاء */
    public function test_a_refusal_falls_on_the_request_that_was_shown(): void
    {
        $by = $this->approver();
        $this->press($this->writer, 'ask');
        $first = (string) $this->request()->id;
        $this->actingAs($by)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('name="asked" value="' . $first . '"', false);
        $this->press($by, 'approve')->assertSessionHasNoErrors();
        $this->press($this->writer, 'cancel', ['reason' => 'كُتب على شركةٍ أخرى خطأً'])->assertSessionHasNoErrors();
        $this->press($by, 'reject', ['note' => 'اذكر من حضر', 'asked' => $first])->assertSessionHasErrors('do');
        $this->assertSame(1, ActDesk::pending($this->act->fresh()) === null ? 0 : 1);
        $now = (string) ActDesk::pending($this->act->fresh())['ap']->id;
        $this->phone($by)->getJson('/api/mobile/v1/ops/law/acts/' . $this->act->id)->assertOk()->assertJsonPath('data.waits.asked', $now);
        $this->press($by, 'reject', ['note' => 'السببُ لا يكفي', 'asked' => $now])->assertSessionHasNoErrors();
        $this->assertSame(0, ActDesk::pending($this->act->fresh()) === null ? 0 : 1);
    }

    public function test_a_refusal_reaches_who_asked_and_the_draft_goes_on(): void
    {
        $by = $this->approver();
        $this->press($this->writer, 'ask');
        $this->press($by, 'reject')->assertSessionHasErrors('note');
        $this->press($by, 'reject', ['note' => 'اذكر من حضر'])->assertSessionHasNoErrors();
        $this->assertSame(['مرفوض', 'مسودة'], [$this->request()->status, $this->state()]);
        $this->assertSame(1, HubNotification::where('user_id', $this->writer->id)->where('text', 'like', '%اذكر من حضر%')->count());
        $this->press($by, 'approve')->assertSessionHasErrors('do');
        $this->actingAs($this->writer)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('رُدّ طلبُ اعتماده')->assertSee('السبب: اذكر من حضر')->assertSee('اطلب اعتمادَه');
        $this->act->fresh()->update(['attended' => 'الشريكان']);
        $this->press($this->writer, 'ask')->assertSessionHasNoErrors();
        // وما حُذف لا يبقى له طلب
        $this->actingAs($this->writer);
        $this->act->fresh()->delete();
        $this->assertSame('ملغى', $this->request()->status);
        $this->press($by, 'approve')->assertNotFound();
    }

    public function test_an_approved_act_is_cancelled_by_two_and_stays_with_its_reason(): void
    {
        $by = $this->approver();
        $this->press($this->writer, 'cancel', ['reason' => 'كُتب على شركةٍ أخرى خطأً'])->assertSessionHasErrors('do');
        $this->approved($this->act);
        $this->press($this->writer, 'cancel', ['reason' => 'خطأ'])->assertSessionHasErrors('reason');
        // عليه ما يستند إليه
        $f = $this->fact($this->entity(), 'director', ['name' => 'سالم الراشد', 'role' => 'مدير'], '2027-03-01');
        DB::table('legal_entity_facts')->where('id', $f->id)->update(['source_module' => 'acts', 'source_id' => $this->act->id]);
        $this->press($this->writer, 'cancel', ['reason' => 'كُتب على شركةٍ أخرى خطأً'])->assertSessionHasErrors('reason');
        $this->actingAs($this->writer)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('لا يُلغى المحضرُ وعليه ما يستند إليه');
        DB::table('legal_entity_facts')->where('id', $f->id)->update(['withdrawn_at' => now()]);
        $this->press($this->writer, 'cancel', ['reason' => 'كُتب على شركةٍ أخرى خطأً'])->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $this->state());
        $this->assertStringNotContainsString('شركةٍ أخرى', json_encode($this->request()->getAttributes(), JSON_UNESCAPED_UNICODE));
        // وما استند إليه بعد الطلب يمنعه أيضاً
        DB::table('legal_entity_facts')->where('id', $f->id)->update(['withdrawn_at' => null]);
        $this->press($by, 'approve')->assertSessionHasErrors();
        DB::table('legal_entity_facts')->where('id', $f->id)->update(['withdrawn_at' => now()]);
        $this->actingAs($by)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->assertSee('طُلب إلغاؤه')->assertSee('كُتب على شركةٍ أخرى خطأً')->assertSee('وافق على إلغائه');
        $this->press($by, 'approve')->assertSessionHasNoErrors();
        $a = $this->act->fresh();
        $this->assertSame([GovernanceAct::CANCELLED, (string) $by->id, 'كُتب على شركةٍ أخرى خطأً'], [$a->status, $a->cancelled_by, $a->cancel_reason]);
        $this->actingAs($this->writer)->get(route('m.show', ['acts', $a->id]))->assertOk()->assertSee('أُلغي')->assertSee('كُتب على شركةٍ أخرى خطأً')->assertDontSee('اطلب إلغاءه');
        // ورقمُه يُكتب به محضرٌ جديد
        $this->assertNotNull($this->minutes(['title' => 'محضرٌ مصحَّح'])->id);
        $this->assertSame(0, LegalDividendPayment::count());
    }

    public function test_the_owner_may_approve_their_own_and_it_is_on_record(): void
    {
        $this->actingAs($this->owner);
        $this->act = $this->minutes(['minute_no' => '30']);
        $this->press($this->owner, 'ask')->assertSessionHasNoErrors();
        $this->press($this->owner, 'approve')->assertSessionHasNoErrors();
        $this->assertSame('معتمد', $this->state());
        $this->assertGreaterThan(0, DB::table('audits')->where('action', \App\Support\Platform\TwoPeople::AUDIT_OWNER_SELF)->where('module', 'acts')->where('record_id', $this->act->id)->count());
    }
}
