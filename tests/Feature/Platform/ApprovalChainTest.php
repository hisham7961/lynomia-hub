<?php

namespace Tests\Feature\Platform;

use App\Models\Approval;
use App\Models\ApprovalEvent;
use App\Models\Attachment;
use App\Models\AuditEntry;
use App\Models\ContractSigner;
use App\Models\HubNotification;
use App\Models\Role;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Collaboration\Inbox;
use App\Support\Platform\ApprovalResult;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\Approvals\ApprovalContent;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\ApprovalService;
use App\Support\Workforce\ExecutionStats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/**
 * D-038: سلسلةُ الموافقة بترتيبها — الثاني لا يحسم قبل الأول، ولا يُعتمد الطلبُ إلا بعد الأخير، ومن أخذ خطوةً لا
 * يأخذ أخرى. بإعدادٍ مطفأ: ما لم يُشغَّل فأيُّ عضوٍ يحسم وحدَه كما كان، وما قُدّم قبل تشغيله لا يتغيّر.
 */
class ApprovalChainTest extends TestCase
{
    use InteractsWithMobileAuth, MakesApprovals;

    private User $first;

    private User $second;

    private User $last;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->first = $this->approver('first@test.local');
        $this->second = $this->approver('second@test.local');
        $this->last = $this->approver('last@test.local');
    }

    private function ordered(bool $on = true): void
    {
        $this->hubSetting('approval.chain_ordered', $on ? '1' : '0');
    }

    /** طلبُ عملٍ مسارُه الأولُ فالثاني، والموافقُ المطلوبُ الأخير */
    private function chained(array $more = []): Approval
    {
        return $this->workRequest($this->employee, $this->last, $more + ['chain' => [$this->first->id, $this->second->id]]);
    }

    private function decide(Approval $ap, User $by, string $what = 'approve', array $in = []): ApprovalResult
    {
        $this->travel(1)->minutes();                 // نداءان في ثانيةٍ واحدة لا ترتيبَ بينهما
        $this->actingAs($by);

        return ApprovalService::decide((string) $ap->id, $what, $by, $in);
    }

    /** @return list<string> */
    private function actions(Approval $ap): array
    {
        return ApprovalEvent::where('approval_id', $ap->id)->orderBy('id')->pluck('action')->all();
    }

    /** @return list<string> من نودي بأن الدورَ وصل إليه، بترتيب النداء */
    private function called(Approval $ap): array
    {
        $names = User::pluck('email', 'id');

        return HubNotification::where('kind', 'approval_turn')->where('record_id', $ap->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn ($n) => Str::before($names[$n->user_id], '@'))->all();
    }

    // ── الافتراضُ سلوكُ اليوم ──

    public function test_by_default_any_member_decides_alone(): void
    {
        $ap = $this->chained();
        $this->assertNull($ap->turn_id);
        $this->assertNull(data_get($ap->meta, 'chain_mode'));
        $this->assertNull(ApprovalChain::sheet($ap));

        $r = $this->decide($ap, $this->second);
        $this->assertTrue($r->decided(), 'الثاني يحسم وحدَه كما كان');
        $this->assertSame(['معتمد', $this->second->id], [$ap->fresh()->status, $ap->fresh()->decided_by]);
        $this->assertSame(['requested', 'approved'], $this->actions($ap));
        $this->assertSame([], $this->called($ap));
    }

    public function test_what_was_submitted_before_it_was_switched_on_stays_as_it_was(): void
    {
        $old = $this->chained();
        $edited = $this->chained(['title' => 'شراءُ كراسٍ']);
        $this->ordered();

        // وتعديلُ القديم لا يُدخله في الترتيب
        $edited->update(['amount' => 90, 'chain' => [$this->second->id, $this->first->id]]);
        $this->assertNull($edited->fresh()->turn_id);
        foreach ([$old, $edited] as $ap) $this->assertTrue($this->decide($ap, $this->second)->decided(), $ap->title);

        // وما قُدّم به يبقى متتابعاً ولو أُطفئ
        $new = $this->chained();
        $this->ordered(false);
        $this->assertSame('not_your_turn', $this->decide($new, $this->second)->reason);
        $new->update(['reason' => 'سببٌ آخر']);
        $this->assertSame($this->first->id, $new->fresh()->turn_id);
    }

    public function test_a_protected_operation_has_no_chain(): void
    {
        $this->ordered();
        $ap = $this->protectedEdit($this->employee, $this->aTask(), ['title' => 'عنوانٌ آخر'], ['title']);
        $this->assertNull($ap->fresh()->turn_id);
        $this->assertTrue($this->decide($ap, $this->second)->did, 'العمليةُ المحمية يحسمها أيُّ معتمِدٍ كما كانت');
    }

    // ── الترتيب ──

    public function test_the_second_waits_for_the_first_and_only_the_last_decides(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $this->assertSame([$this->first->id, ['first']], [$ap->turn_id, $this->called($ap)]);

        foreach ([$this->second, $this->last] as $u) {
            $r = $this->decide($ap, $u);
            $this->assertSame([403, 'not_your_turn'], [$r->status, $r->reason]);
            $this->assertSame('not_your_turn', $this->decide($ap, $u, 'reject')->reason, 'ولا يرفض قبل دوره');
        }
        $stranger = $this->approver('stranger@test.local');
        $this->assertSame('not_waiting', $this->decide($ap, $stranger)->reason);

        $r = $this->decide($ap, $this->first);
        $this->assertSame(['step_approved', 200, false, false], [$r->code, $r->status, $r->decided(), $r->did]);
        $this->assertStringContainsString('second@test.local (الخطوة 2 من 3)', $r->message);
        $a = $ap->fresh();
        $this->assertTrue($a->isPending(), 'اعتُمد الطلبُ بأوّل خطوة');
        $this->assertSame([null, null, $this->second->id], [$a->decided_at, $a->decided_by, $a->turn_id]);
        $this->assertSame(0, HubNotification::where('user_id', $this->employee->id)->where('text', 'like', '%اعتُمد طلبك%')->count(), 'قيل لصاحبه إنه اعتُمد');

        $again = $this->decide($ap, $this->first);
        $this->assertSame([422, 'step_taken'], [$again->status, $again->reason]);

        $this->assertSame('step_approved', $this->decide($ap, $this->second)->code);
        $done = $this->decide($ap, $this->last);
        $this->assertSame('approved', $done->code);
        $a = $ap->fresh();
        $this->assertSame(['معتمد', $this->last->id, null], [$a->status, $a->decided_by, $a->turn_id]);
        $this->assertSame(['first', 'second', 'last'], $this->called($ap), 'كلٌّ يُنادى مرّةً حين يصل إليه الدور');
        $this->assertSame(1, HubNotification::where('user_id', $this->employee->id)->where('text', 'like', '%اعتُمد طلبك%')->count());

        $steps = ApprovalEvent::where('approval_id', $ap->id)->whereIn('action', ['step', 'approved'])->orderBy('id')->get();
        $this->assertSame([[1, $this->first->id], [2, $this->second->id], [3, $this->last->id]], $steps->map(fn ($e) => [$e->step, $e->actor_id])->all());
        $this->assertSame(6, ApprovalEvent::where('approval_id', $ap->id)->where('action', 'refused')->count());
    }

    public function test_a_refusal_at_any_step_closes_it(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $this->decide($ap, $this->first);
        $r = $this->decide($ap, $this->second, 'reject', ['note' => 'خارج الميزانية']);
        $this->assertSame('rejected', $r->code);
        $a = $ap->fresh();
        $this->assertSame(['مرفوض', $this->second->id, 'خارج الميزانية', null], [$a->status, $a->decided_by, $a->decision_note, $a->turn_id]);
        $this->assertSame('already_decided', $this->decide($ap, $this->last)->reason);
        $this->assertSame(['done', 'refused', 'wait'], array_column(ApprovalChain::sheet($a)['steps'], 'state'));
    }

    /** ومن رفض بتوقيع الوثيقة في دوره: يُغلق الطلب، ويبلغ صاحبَه بسببه */
    public function test_a_refusal_by_signature_closes_it_and_reaches_the_author(): void
    {
        $this->ordered();
        $ap = $this->chained();
        auth()->logout();
        $this->assertSame('rejected', ApprovalService::bySignature($this->signed($ap, $this->first), 'reject', 'لا ميزانية')->code);
        $this->assertSame(['مرفوض', $this->first->id], [$ap->fresh()->status, $ap->fresh()->decided_by]);
        $this->assertSame(["رُفض طلبك: {$ap->title} — السبب: لا ميزانية — بقرار من {$this->first->name}"],
            HubNotification::where('user_id', $this->employee->id)->where('record_id', $ap->id)->where('text', 'like', 'رُفض طلبك%')->orderBy('id')->pluck('text')->all());
    }

    public function test_one_name_is_one_step_and_the_author_has_none(): void
    {
        $this->ordered();
        $author = $this->approver('author@test.local');
        $ap = $this->workRequest($author, $this->first, ['chain' => [$author->id, $this->first->id, $this->second->id, $this->first->id, (string) Str::uuid()]]);
        $this->assertSame([$this->first->id, $this->second->id], ApprovalChain::steps($ap));

        // لم يسمِّ غيرَ نفسه: لا خطوةَ فيه، ويحسمه مالكُ النظام كما هو اليوم
        $self = $this->workRequest($author, $author);
        $this->assertNull($self->turn_id);
        $this->assertSame('own_request', $this->decide($self, $author)->reason);
        $this->assertSame('not_waiting', $this->decide($self, $this->first)->reason);
        $this->assertTrue($this->decide($self, $this->owner)->decided());
    }

    // ── مالكُ النظام بدل الغائب ──

    public function test_only_the_owner_takes_the_step_of_who_is_absent_and_it_is_recorded(): void
    {
        $this->ordered();
        $this->first->update(['status' => 'موقوف']);
        $ap = $this->chained();
        $this->assertSame([], $this->called($ap));
        $told = HubNotification::where('record_id', $ap->id)->where('user_id', $this->owner->id)->sole();
        $this->assertStringContainsString('عند first@test.local ولا يستطيع الحسمَ الآن', $told->text);
        $this->assertFalse(ApprovalChain::sheet($ap)['steps'][0]['able']);

        $this->assertSame('not_active', $this->decide($ap, $this->first)->reason);
        $this->assertSame('turn_unseen', $this->decide($ap, $this->owner)->reason, 'المالكُ لم يُقل له لمن الدور');
        $this->assertSame([409, 'turn_unseen'], (fn ($r) => [$r->status, $r->reason])($this->decide($ap, $this->owner, 'approve', ['seen_step' => 2])));
        $this->assertSame('step_approved', $this->decide($ap, $this->owner, 'approve', ['seen_step' => 1])->code);

        $a = $ap->fresh();
        $this->assertSame([$this->second->id, true], [$a->turn_id, $a->isPending()], 'أخذ خطوةَ الغائب وحدَها');
        $e = ApprovalEvent::where('approval_id', $ap->id)->where('action', 'step')->sole();
        $this->assertSame([$this->owner->id, 1, 'بدلاً من first@test.local'], [$e->actor_id, $e->step, $e->note]);
        $audit = AuditEntry::where('action', ApprovalChain::IN_PLACE)->sole();
        $this->assertSame([$this->owner->id, $this->first->id, 'وافق'], [$audit->user_id, data_get($audit->after, 'of'), data_get($audit->after, 'decision')]);
        $this->assertSame($this->owner->name, ApprovalChain::sheet($a)['steps'][0]['by']);

        // وصاحبُ الخطوة إن عاد يُقال له إنها أُخذت، لا إن دورَه لم يصل
        $this->first->update(['status' => 'نشط']);
        $this->assertSame('step_gone', $this->decide($ap, $this->first->fresh())->reason);

        // ومن أخذ خطوةً لا يأخذ أخرى، ولو كان المالك — ويرفض
        $r = $this->decide($ap, $this->owner, 'approve', ['seen_step' => 2]);
        $this->assertSame([422, 'step_taken'], [$r->status, $r->reason]);
        $this->assertSame('rejected', $this->decide($ap, $this->owner, 'reject')->code);
        $this->assertSame(2, AuditEntry::where('action', ApprovalChain::IN_PLACE)->count());
    }

    public function test_an_owner_with_a_later_step_keeps_it_for_that_step(): void
    {
        $this->ordered();
        $ap = $this->workRequest($this->employee, $this->owner, ['chain' => [$this->first->id]]);
        $r = $this->decide($ap, $this->owner, 'approve', ['seen_step' => 1]);
        $this->assertSame([403, 'own_step_later'], [$r->status, $r->reason]);
        $this->decide($ap, $this->first);
        $this->assertSame('approved', $this->decide($ap, $this->owner)->code, 'وفي دوره يحسم بلا قيد');
        $this->assertSame(0, AuditEntry::where('action', ApprovalChain::IN_PLACE)->count());
    }

    // ── ما وُوفق عليه هو ما رُئي ──

    public function test_a_change_drops_the_steps_already_taken(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $this->decide($ap, $this->first);
        $this->travel(1)->minutes();
        $this->actingAs($this->employee);
        $ap->fresh()->update(['amount' => 90000]);
        $a = $ap->fresh();
        $this->assertSame([$this->first->id, 1], [$a->turn_id, ApprovalChain::step($a)], 'موافقةُ الأول كانت على مبلغٍ آخر');
        $this->assertSame(['first', 'second', 'first'], $this->called($ap));

        // والسلسلةُ نفسُها إن تغيّرت: لا يُسقَط عضوٌ بعد أن وافق من قبله
        $this->decide($ap, $this->first);
        $this->decide($ap, $this->second);
        $this->actingAs($this->employee);
        $ap->fresh()->update(['chain' => [$this->second->id]]);
        $a = $ap->fresh();
        $this->assertSame([[$this->second->id, $this->last->id], $this->second->id], [ApprovalChain::steps($a), $a->turn_id]);
        $this->assertContains('rerouted', $this->actions($ap));
        $this->assertSame(1, HubNotification::where('user_id', $this->first->id)->where('text', 'like', '%سقطت موافقتُك%')->count());

        // وما لا يغيّر أحداً ولا محتوى لا يعيد شيئاً
        $this->decide($ap, $this->second);
        $before = $this->actions($ap);
        $ap->fresh()->update(['chain' => [$this->second->id, $this->last->id], 'archived' => false]);
        $this->assertSame([$this->last->id, $before], [$ap->fresh()->turn_id, $this->actions($ap)]);
    }

    /** عضوٌ لاحقٌ كان يحذف من قبله ثم يعتمد وحدَه: مسارُ المتتابع لصاحب الطلب ولمالك النظام، من كلِّ باب */
    public function test_only_the_author_and_the_owner_change_the_route_of_an_ordered_request(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $route = [$this->first->id, $this->second->id, $this->last->id];
        $form = ['title' => $ap->title, 'type' => $ap->type, 'amount' => '1500', 'currency' => 'د.ك', 'reason' => $ap->reason];
        $say = 'مسارُ طلبٍ يمرّ بالترتيب يغيّره صاحبُه أو مالكُ النظام';
        $kept = function (string $door) use ($ap, $route): void {
            $a = $ap->fresh();
            $this->assertSame([$route, 1, $this->first->id, (string) $this->last->id], [ApprovalChain::steps($a), ApprovalChain::step($a), $a->turn_id, (string) $a->approver_id], $door);
        };

        // الويب: حذفُ من قبله، وتبديلُ «الموافق المطلوب» بنفسه
        $web = fn (User $u, array $more) => $this->actingAs($u)->put(route('m.update', ['approvals', $ap->id]), $more + $form + ['_version' => $ap->fresh()->version]);
        $web($this->second, ['approverId' => $this->last->id, 'chain' => [$this->second->id]])->assertSessionHasErrors('chain');
        $this->assertStringContainsString($say, session('errors')->first('chain'));
        $web($this->last, ['approverId' => $this->last->id, 'chain' => ['']])->assertSessionHasErrors('chain');
        $kept('الويب');
        // وما لم يُرسله النموذجُ لا يُفرَّغ: يعدّل غيرَ المسار ويبقى المسارُ كما هو
        $web($this->second, ['reason' => 'سببٌ أوضح'])->assertSessionHasNoErrors();
        $this->assertSame('سببٌ أوضح', $ap->fresh()->reason);
        $kept('الويب بلا الحقلين');
        $page = (string) $this->get(route('m.edit', ['approvals', $ap->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="chain[]"', $page);
        $this->assertStringNotContainsString('name="approverId"', $page);
        $this->assertStringContainsString('يغيّره صاحبُ الطلب أو مالكُ النظام', $page);

        // مفتاحُ التكامل والجوال، والاستبدالُ الكاملُ بلا الحقلين لا يفرّغهما
        $key = ['Authorization' => 'Bearer ' . $this->apiToken($this->second)];
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/approvals/' . $ap->id, ['chain' => [$this->second->id]], $key)->assertStatus(422);
        $this->putJson('/api/v1/approvals/' . $ap->id, $form, $key)->assertOk();
        $phone = $this->bearer($this->mobileLogin($this->second, (string) Str::uuid())['access_token']);
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/mobile/v1/approvals/' . $ap->id, ['approverId' => $this->second->id], $phone)->assertStatus(422)
            ->assertJsonPath('errors.chain.0', fn ($x) => str_contains((string) $x, $say));
        $kept('المفتاح والجوال');

        // واستعادةُ نسخةٍ كان المسارُ فيها غيرَه
        $this->actingAs($this->employee);
        $ap->fresh()->update(['chain' => [$this->second->id, $this->first->id]]);
        $was = (int) $ap->fresh()->version - 1;
        $this->assertSame($this->second->id, $ap->fresh()->turn_id, 'وصاحبُه يغيّره');
        $this->actingAs($this->last)->post(route('m.version.restore', ['approvals', $ap->id, $was]));
        $this->assertSame($this->second->id, $ap->fresh()->turn_id, 'النسخُ بابٌ خلفيّ للمسار');

        // ومالكُ النظام يغيّره من النموذج
        $web($this->owner, ['approverId' => $this->last->id, 'chain' => [$this->first->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->first->id, $this->last->id], ApprovalChain::steps($ap->fresh()));
        $this->assertStringContainsString('name="approverId"', (string) $this->get(route('m.edit', ['approvals', $ap->id]))->getContent());
    }

    /** وحيث يحسم أيُّ عضوٍ وحدَه فالمسارُ كما كان يُعدَّل */
    public function test_the_route_of_a_request_any_member_decides_is_changed_as_before(): void
    {
        $ap = $this->chained();
        $this->ordered();
        $this->actingAs($this->second)->put(route('m.update', ['approvals', $ap->id]), ['title' => $ap->title, 'type' => $ap->type, 'amount' => '1500',
            'approverId' => $this->second->id, 'chain' => [''], '_version' => $ap->version])->assertSessionHasNoErrors();
        $this->assertSame([(string) $this->second->id, null], [(string) $ap->fresh()->approver_id, $ap->fresh()->chain]);
        $this->assertStringContainsString('name="approverId"', (string) $this->get(route('m.edit', ['approvals', $ap->id]))->assertOk()->getContent());
    }

    private function paper(Approval $ap, string $what): Attachment
    {
        return Attachment::create(['module' => 'approvals', 'record_id' => $ap->id, 'disk' => 'local', 'path' => 'x/' . $what . '.pdf',
            'original_name' => 'فاتورة.pdf', 'size' => 10, 'checksum' => hash('sha256', $what)]);
    }

    /** الفاتورةُ من محتوى الطلب: ما وُوفق عليه وفيه غيرُها لم يُوافَق عليه */
    public function test_a_paper_added_removed_or_brought_back_drops_the_steps_taken_on_the_old_one(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $file = $this->paper($ap, 'أولى');
        $first = fn () => [$ap->fresh()->turn_id === $this->first->id, ApprovalChain::step($ap->fresh())];
        foreach ([
            'أُضيف إليه مرفق' => fn () => $this->paper($ap, 'ثانية'),
            // كلٌّ من نسخةٍ مقروءةٍ من جديد كما يقع في الطلب: ما أُنشئ في العمليّة نفسِها يبقى «جديداً» في ذاكرتها
            'حُذف منه مرفق' => fn () => Attachment::findOrFail($file->id)->delete(),
            'أُضيف إليه مرفق ' => fn () => Attachment::withTrashed()->findOrFail($file->id)->restore(),
        ] as $note => $do) {
            $this->assertSame('step_approved', $this->decide($ap, $this->first)->code, $note);
            $this->travel(1)->minutes();
            $this->actingAs($this->employee);
            $do();
            $this->assertSame([true, 1], $first(), $note);
            $this->assertSame(ApprovalContent::digest($ap->fresh()), $ap->fresh()->payload_digest, $note);
            $e = ApprovalEvent::where('approval_id', $ap->id)->where('action', 'amended')->orderByDesc('id')->firstOrFail();
            $this->assertSame([trim($note), (string) $this->employee->id], [$e->note, (string) $e->actor_id]);
        }
        $this->assertSame(3, HubNotification::where('user_id', $this->first->id)->where('kind', 'approval_turn')->where('text', 'like', '%الخطوة 1 من 3%')->count() - 1, 'ويُنادى من جديدٍ كلَّ مرّة');

        // وما لا يغيّر الورقةَ لا يغيّر الطلب: عدّادُ التنزيل ووصفُها
        $this->decide($ap, $this->first);
        $was = (int) $ap->fresh()->version;
        $file->fresh()->forceFill(['note' => 'وصفٌ'])->save();
        $this->assertSame([$was, $this->second->id], [(int) $ap->fresh()->version, $ap->fresh()->turn_id]);
        // ومرفقُ وحدةٍ أخرى لا يمسّه، ولو حمل المعرّفَ نفسَه
        Attachment::create(['module' => 'tasks', 'record_id' => $ap->id, 'disk' => 'local', 'path' => 'x/t.pdf', 'original_name' => 't.pdf', 'size' => 1]);
        $this->assertSame($was, (int) $ap->fresh()->version);
    }

    public function test_a_step_is_taken_back_until_the_next_one_answers(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $this->assertSame('not_decided', ApprovalLife::whyNotTakenBack($ap, $this->first));
        $this->decide($ap, $this->first);

        $this->actingAs($this->second);
        $this->assertSame('not_yours_to_take_back', ApprovalLife::takeBack($ap->id, $this->second, 'تراجعت')->reason);
        $this->actingAs($this->first);
        $this->assertSame('taken_back', ApprovalLife::takeBack($ap->id, $this->first, 'قرأت غيرَ المرفق')->code);
        $this->assertSame([$this->first->id, 1], [$ap->fresh()->turn_id, ApprovalChain::step($ap->fresh())]);
        $this->assertSame(1, HubNotification::where('user_id', $this->second->id)->where('text', 'like', '%عاد الدورُ إلى صاحبها%')->count());
        $this->assertSame('not_your_turn', $this->decide($ap, $this->second)->reason);

        // وبعد القرار يعود إلى الخطوة الأخيرة وحدَها
        foreach ([$this->first, $this->second, $this->last] as $u) $this->decide($ap, $u);
        $this->assertSame('معتمد', $ap->fresh()->status);
        $this->assertSame('not_yours_to_take_back', ApprovalLife::whyNotTakenBack($ap->fresh(), $this->first));
        $this->actingAs($this->last);
        $this->assertSame('taken_back', ApprovalLife::takeBack($ap->id, $this->last, 'المبلغُ خطأ')->code);
        $this->assertSame([$this->last->id, 3, true], [$ap->fresh()->turn_id, ApprovalChain::step($ap->fresh()), $ap->fresh()->isPending()]);
        $this->assertSame('approved', $this->decide($ap, $this->last)->code);
    }

    // ── التوقيع ──

    private function signed(Approval $ap, User ...$signers): SignRequest
    {
        $this->travel(1)->minutes();
        $req = SignRequest::create(['title' => 'وثيقةُ الطلب', 'link_module' => 'approvals', 'link_id' => $ap->id, 'mode' => 'متوازٍ', 'body' => 'نص',
            'pass' => 'x', 'token' => Str::random(48), 'verify_code' => Str::random(10), 'doc_hash' => hash('sha256', 'نص'), 'status' => 'وُقّع',
            'opts' => ['approval_digest' => ApprovalContent::digest($ap)], 'created_by' => $this->owner->id]);
        foreach ($signers as $i => $u) {
            ContractSigner::create(['request_id' => $req->id, 'name' => $u->name, 'email' => $u->email, 'role' => 'موقّع', 'order' => $i + 1, 'status' => 'وُقّع', 'token' => Str::random(48)]);
        }

        return $req;
    }

    public function test_a_signature_is_the_step_of_its_signer_in_turn_only(): void
    {
        $this->ordered();
        $ap = $this->chained();
        auth()->logout();
        $r = ApprovalService::bySignature($this->signed($ap, $this->last), 'approve');
        $this->assertSame([403, 'signed_out_of_turn'], [$r->status, $r->reason]);
        $this->assertSame($this->first->id, $ap->fresh()->turn_id, 'توقيعُ الأخير لا يتخطّى من قبله');
        // وصاحبُ دورٍ سُحبت منه صلاحيةُ الاعتماد: توقيعُه لا يأخذ خطوةً تردّه عنها الشاشة
        $this->first->role->forceFill(['flags' => []])->save();
        $this->assertSame([403, 'signer_no_right'], [($r = ApprovalService::bySignature($this->signed($ap, $this->first), 'approve'))->status, $r->reason]);
        $this->assertSame($this->first->id, $ap->fresh()->turn_id);
        $this->first->role->forceFill(['flags' => ['approve' => 1]])->save();

        // وثيقةٌ وقّعها الأولُ والثاني تأخذ خطوتيهما، ويُنادى الثالثُ وحدَه
        $r = ApprovalService::bySignature($this->signed($ap, $this->second, $this->first), 'approve');
        $this->assertSame(['step_approved', $this->last->id], [$r->code, $ap->fresh()->turn_id]);
        $this->assertSame(['first', 'last'], $this->called($ap));
        $told = fn () => HubNotification::where('user_id', $this->employee->id)->where('record_id', $ap->id)->where('text', 'like', 'اعتُمد طلبك:%')->pluck('text')->all();
        $this->assertSame([], $told(), 'لا يُقال لصاحبه «اعتُمد» قبل الخطوة الأخيرة');
        $this->assertSame('approved', ApprovalService::bySignature($this->signed($ap, $this->last), 'approve')->code);
        $this->assertSame(['معتمد', $this->last->id], [$ap->fresh()->status, $ap->fresh()->decided_by]);
        $this->assertSame(["اعتُمد طلبك: {$ap->title} — بقرار من {$this->last->name}"], $told());
    }

    // ── القوائم ──

    public function test_waiting_on_me_means_it_is_my_turn(): void
    {
        $plain = $this->workRequest($this->employee, $this->last, ['title' => 'طلبٌ بلا ترتيب', 'chain' => [$this->first->id, $this->second->id]]);
        $this->ordered();
        $ap = $this->chained(['title' => 'طلبٌ متتابع']);

        $lists = function (User $u): array {
            $this->actingAs($u);
            $this->app->forgetScopedInstances();

            return [
                'awaiting' => hub_approvals_awaiting($u)->orderBy('title')->pluck('title')->all(),
                'inbox' => collect(Inbox::items($u))->where('kind', 'approval')->pluck('title')->sort()->values()->all(),
            ];
        };
        $both = ['طلبٌ بلا ترتيب', 'طلبٌ متتابع'];
        $this->assertSame(['awaiting' => $both, 'inbox' => $both], $lists($this->first));
        foreach ([$this->second, $this->last] as $u) $this->assertSame(['awaiting' => ['طلبٌ بلا ترتيب'], 'inbox' => ['طلبٌ بلا ترتيب']], $lists($u), $u->email);
        $this->assertSame(['طلبٌ بلا ترتيب'], $lists($this->owner)['awaiting'], 'لا يُنسب إلى المالك ما ينتظر غيرَه');

        $w = fn (User $u) => ExecutionStats::people([$u->id], \App\Support\Platform\TimeRange::fromRequest(new \Illuminate\Http\Request(['range' => '30d'])), $this->owner)[$u->id]['approvals_waiting'];
        $this->assertSame([2, 1, 1], [$w($this->first), $w($this->second), $w($this->last)]);

        $this->decide($ap, $this->first);
        $this->assertSame($both, $lists($this->second)['awaiting']);
        $this->assertSame(['طلبٌ بلا ترتيب'], $lists($this->first)['awaiting']);
        $this->assertSame([1, 2, 1], [$w($this->first), $w($this->second), $w($this->last)]);
        $this->assertTrue(hub_approval_waits_on($this->first, $plain));
    }

    /** من بلغه الدورُ ثم أُوقف حسابُه أو سُحب حقُّه أو خرج الطلبُ من نطاقه: خطوتُه لمالك النظام، ففي قائمته تظهر */
    public function test_a_turn_held_by_someone_who_can_no_longer_decide_waits_on_the_owner(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $lists = function (User $u) use ($ap): array {
            $this->actingAs($u);
            $this->app->forgetScopedInstances();
            $phone = $this->withHeaders($this->bearer($this->mobileLogin($u, (string) Str::uuid())['access_token']))->getJson('/api/mobile/v1/approvals')->assertOk()->json('data');
            $this->flushHeaders();
            $this->actingAs($u);

            return [
                in_array((string) $ap->id, array_map('strval', hub_approvals_awaiting($u)->pluck('id')->all()), true),
                collect(Inbox::items($u))->where('kind', 'approval')->contains(fn ($x) => str_contains((string) $x['url'], (string) $ap->id)),
                in_array((string) $ap->id, array_column($phone, 'id'), true),
                str_contains((string) $this->get(route('morning'))->assertOk()->getContent(), (string) $ap->id),
            ];
        };
        $role = $this->first->role;
        [$all, $none] = [[true, true, true, true], [false, false, false, false]];
        // الدورُ عند من يحسمه: لا ينتظر المالكَ إلا في طابور الجوال (يأخذ منه خطوةَ الغائب إن شاء)
        $this->assertSame([false, false, true, false], $lists($this->owner));

        foreach ([
            'أُوقف حسابُه' => [fn () => $this->first->update(['status' => 'موقوف']), fn () => $this->first->update(['status' => 'نشط'])],
            'سُحب حقُّ الاعتماد' => [fn () => $role->update(['flags' => []]), fn () => $role->update(['flags' => ['approve' => 1]])],
            'حُجبت عنه الوحدة' => [fn () => $role->update(['matrix' => ['approvals' => []] + $role->matrix]), fn () => $role->update(['matrix' => ['approvals' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]] + $role->matrix])],
            'خرج من نطاقه' => [fn () => $this->first->update(['companies' => [\App\Models\Company::create(['name_ar' => 'أخرى'])->id]]), fn () => $this->first->update(['companies' => null, 'company_reach' => 'all'])],
        ] as $why => [$out, $back]) {
            $out();
            $this->assertSame($all, $lists($this->owner), $why);
            $this->assertSame([false, false, false, false], $lists($this->second), $why . ': ولا ينتظر من بعده');
            $back();
            $role->refresh();
            $this->first->refresh();
            $this->assertSame([false, false, true, false], $lists($this->owner), $why . ' ثم عاد');
        }

        // ومن طلبه بلغه دورُه: لا يحسم طلبَه، فخطوتُه للمالك
        $ap->fresh()->forceFill(['requested_by' => $this->first->id])->save();
        $this->assertSame($all, $lists($this->owner));

        // ومن الصندوق لا يأخذ خطوةَ غيره بضغطةٍ لا تقول لمن هي: يفتح الطلبَ أوّلاً
        $row = collect(Inbox::items($this->owner))->firstWhere('kind', 'approval');
        $this->assertNull($row['act']);
        $this->assertStringContainsString('افتحه لتأخذ خطوتَه', $row['why']);
    }

    public function test_what_is_stuck_costs_a_question_for_each_holder_not_for_each_request(): void
    {
        $this->ordered();
        foreach (range(1, 6) as $i) $this->chained(['title' => 'طلب ' . $i]);
        $this->app->forgetScopedInstances();
        hub_approvals_awaiting($this->owner)->count();       // ما يُحفظ للطلب كلِّه
        $ask = function (): int {
            $n = 0;
            $on = true;
            DB::listen(function () use (&$n, &$on) { if ($on) $n++; });
            hub_approvals_awaiting($this->owner)->count();
            $on = false;

            return $n;
        };
        $few = $ask();
        foreach (range(7, 20) as $i) $this->chained(['title' => 'طلب ' . $i]);
        $this->assertSame($few, $ask());
    }

    public function test_the_author_is_told_whose_turn_it_is(): void
    {
        $this->ordered();
        $ap = $this->chained(['title' => 'متتابع']);
        $this->ordered(false);
        $plain = $this->chained(['title' => 'بلا ترتيب']);
        $portal = fn () => html_entity_decode(strip_tags((string) $this->actingAs($this->employee)->get(route('portal.me'))->assertOk()->getContent()));
        $this->assertStringContainsString('الدورُ الآن: first@test.local (الخطوة 1 من 3)', $portal());
        $this->assertStringContainsString('ينتظر القرار', $portal());
        $this->decide($ap, $this->first);
        $this->assertStringContainsString('الدورُ الآن: second@test.local (الخطوة 2 من 3)', $portal());

        $this->app['auth']->forgetGuards();
        $rows = collect($this->withHeaders($this->bearer($this->mobileLogin($this->employee, (string) Str::uuid())['access_token']))->getJson('/api/mobile/v1/approvals?mine=1')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('second@test.local (الخطوة 2 من 3)', $rows[$ap->id]['waiting_on']);
        $this->assertNull($rows[$plain->id]['waiting_on']);

        // والأسماءُ في استعلامٍ واحدٍ مهما كثرت الطلبات
        $this->ordered();
        $many = [$ap->fresh(), $plain->fresh(), $this->chained(['title' => 'ثانٍ']), $this->chained(['title' => 'ثالث'])];
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertCount(3, ApprovalChain::standings($many));
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_the_last_day_reminder_goes_to_whose_turn_it_is(): void
    {
        $this->hubSetting('approval.expire_days', '2');
        $this->ordered();
        $ap = $this->chained();
        $this->travelTo($ap->expires_at->copy()->setTime(9, 0));
        ApprovalLife::lastDay();
        $this->assertSame([$this->first->id], HubNotification::where('kind', 'approval_due')->pluck('user_id')->all());
    }

    // ── الشاشة ──

    public function test_the_page_shows_the_steps_and_offers_only_what_passes(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $page = fn (User $u) => $this->actingAs($u)->get(route('m.show', ['approvals', $ap->id]))->assertOk();

        $page($this->second)->assertSee('الدورُ عنده الآن')->assertSee('لم يصل إليه الدور')->assertSee('لم يصل إليك الدورُ بعد')
            ->assertDontSee('approvals/' . $ap->id . '/approve', false);
        $page($this->first)->assertSee('وافق على خطوتي')->assertSee('ينتقل الدورُ إلى second@test.local')->assertSee('name="seen_step" value="1"', false);
        $page($this->owner)->assertSee('وافق بدلاً منه')->assertSee('تُسجَّل استثناءً باسمك');

        $this->actingAs($this->first)->post(route('approvals.approve', $ap->id), ['seen_step' => 1])->assertSessionHas('ok');
        $page($this->second)->assertSee('وافق على خطوتي')->assertSee('سيرة الطلب');
        $page($this->first)->assertSee('استرجاع آخر موافقة')->assertDontSee('approvals/' . $ap->id . '/approve', false);
        // نقرةُ المالك على صفحةٍ فتحها قبل أن يوافق الأول لا تأخذ خطوةَ الثاني
        $this->actingAs($this->owner)->post(route('approvals.approve', $ap->id), ['seen_step' => 1])->assertSessionHasErrors('approval');
        $this->assertSame($this->second->id, $ap->fresh()->turn_id);
        $this->actingAs($this->second)->post(route('approvals.approve', $ap->id), ['seen_step' => 2])->assertSessionHas('ok');
        $page($this->last)->assertSee('✓ اعتماد')->assertDontSee('وافق على خطوتي');
    }

    public function test_the_form_asks_for_an_order_only_when_it_means_something(): void
    {
        $form = fn () => $this->actingAs($this->owner)->get(route('m.create', 'approvals'))->assertOk();
        $form()->assertSee('type="checkbox" name="chain[]"', false)->assertDontSee('الخطوة 1');
        $this->ordered();
        $form()->assertDontSee('type="checkbox" name="chain[]"', false)->assertSee('الخطوة 1')->assertSee(ApprovalChain::HINT);

        // والترتيبُ الذي اختير هو ما يُحفظ، والخاناتُ الفارغةُ لا خطوات
        $this->actingAs($this->owner)->post(route('m.store', 'approvals'), ['title' => 'شراءُ مكيّف', 'type' => 'مصروف', 'approverId' => $this->last->id,
            'chain' => [$this->second->id, '', $this->first->id, '']])->assertSessionHasNoErrors();
        $ap = Approval::where('title', 'شراءُ مكيّف')->sole();
        $this->assertSame([$this->second->id, $this->first->id, $this->last->id], ApprovalChain::steps($ap));
        $this->assertSame($this->second->id, $ap->turn_id);
        $edit = $this->get(route('m.edit', ['approvals', $ap->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/الخطوة 1".*?value="' . $this->second->id . '" selected.*?الخطوة 2".*?value="' . $this->first->id . '" selected/s', $edit);
    }

    // ── الجوال ──

    public function test_the_phone_sees_the_chain_and_takes_its_step(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $this->app['auth']->forgetGuards();
        $t = fn (User $u) => $this->bearer($this->mobileLogin($u, (string) Str::uuid())['access_token']);
        [$one, $two, $own, $mine] = [$t($this->first), $t($this->second), $t($this->owner), $t($this->employee)];
        $show = fn (array $h) => $this->withHeaders($h)->getJson('/api/mobile/v1/approvals/' . $ap->id)->assertOk()->json('data.approval');
        $queue = fn (array $h) => array_column($this->withHeaders($h)->getJson('/api/mobile/v1/approvals')->assertOk()->json('data'), 'id');

        $a = $show($two);
        $this->assertFalse($a['can_decide']);
        $this->assertSame([1, 3, 'first@test.local', null, false], [$a['chain']['step'], $a['chain']['of'], $a['chain']['turn_name'], $a['chain']['instead_of'], $a['chain']['can_reject']]);
        $this->assertStringContainsString('لم يصل إليك الدورُ بعد', $a['chain']['blocked']);
        $this->assertSame([[$ap->id], [], [$ap->id]], [$queue($one), $queue($two), $queue($own)]);
        $this->assertSame([true, 'first@test.local'], [$show($own)['can_decide'], $show($own)['chain']['instead_of']]);
        $this->assertSame(['now', 'wait', 'wait'], array_column($show($mine)['chain']['steps'], 'state'));

        $go = fn (array $h, array $in = []) => $this->withHeaders($h)->postJson('/api/mobile/v1/approvals/' . $ap->id . '/approve', $in);
        $go($two)->assertStatus(403)->assertJsonPath('details.reason', 'not_your_turn');
        // تطبيقٌ أقدمُ لا يعرض السلسلة: صاحبُ الدور يوافق به كما هو، والمالكُ لا يأخذ به خطوةَ غيره
        $go($own)->assertStatus(409)->assertJsonPath('details.reason', 'turn_unseen');
        $go($one)->assertOk()->assertJsonPath('data.code', 'step_approved')->assertJsonPath('data.approval.status', 'معلّق');
        $this->assertTrue($show($one)['can_take_back']);
        $this->assertSame([[], [$ap->id]], [$queue($one), $queue($two)]);
        $go($own, ['seen_step' => 2])->assertOk()->assertJsonPath('data.code', 'step_approved');
        $this->assertSame($this->last->id, $ap->fresh()->turn_id);
    }

    public function test_the_phone_is_told_that_order_matters(): void
    {
        $this->app['auth']->forgetGuards();
        $h = $this->bearer($this->mobileLogin($this->owner, (string) Str::uuid())['access_token']);
        $field = function () use ($h) {
            $m = collect($this->withHeaders($h)->getJson('/api/mobile/v1/schema')->assertOk()->json('data.modules'))->firstWhere('key', 'approvals');

            return collect($m['fields'])->firstWhere('key', 'chain');
        };
        $this->assertSame([false, null], [$field()['ordered'], $field()['hint']]);
        $this->ordered();
        $this->assertSame([true, ApprovalChain::HINT], [$field()['ordered'], $field()['hint']]);
    }

    public function test_a_held_call_is_dropped_when_the_turn_has_moved(): void
    {
        $this->ordered();
        $ap = $this->chained();
        $n = HubNotification::where('kind', 'approval_turn')->where('record_id', $ap->id)->sole();
        $m = new \App\Models\OutboxMessage(['channel' => 'push', 'kind' => 'approval_turn', 'text' => 'x']);
        $m->forceFill(['notification_id' => $n->id, 'user_id' => $n->user_id]);
        $this->assertNull(\App\Support\Collaboration\HeldMessage::moot($m));
        $this->decide($ap, $this->owner, 'approve', ['seen_step' => 1]);
        $this->assertSame('انتقل الدورُ إلى غيره', \App\Support\Collaboration\HeldMessage::moot($m));
    }
}
