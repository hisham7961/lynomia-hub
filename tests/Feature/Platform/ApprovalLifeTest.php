<?php

namespace Tests\Feature\Platform;

use App\Models\Approval;
use App\Models\ApprovalEvent;
use App\Models\Attachment;
use App\Models\HubNotification;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\ApprovalService;
use Illuminate\Support\Str;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** D-036 وD-037: طلبٌ ينتهي، ويُسحب، ويحلّ محلَّه أحدثُ منه، ويُسترجع قرارٌ لم يُبنَ عليه شيء — وكلُّ خطوةٍ مسجَّلة. */
class ApprovalLifeTest extends TestCase
{
    use MakesApprovals;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->boss = $this->approver('boss@test.local');
    }

    private function decide(Approval $ap, User $by, string $what = 'approve', array $in = []): \App\Support\Platform\ApprovalResult
    {
        $this->actingAs($by);

        return ApprovalService::decide((string) $ap->id, $what, $by, $in);
    }

    /** @return list<string> */
    private function actions(Approval $ap): array
    {
        return ApprovalEvent::where('approval_id', $ap->id)->orderBy('id')->pluck('action')->all();
    }

    // ── الانتهاء ──

    public function test_by_default_nothing_expires(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->assertNull($ap->expires_at);
        $this->travel(400)->days();
        $this->assertSame(0, ApprovalLife::expireDue());
        $this->assertSame(0, ApprovalLife::lastDay());
        $this->assertTrue($this->decide($ap, $this->boss)->decided(), 'الافتراضُ سلوكُ اليوم: طلبٌ لم يُحسم سنةً يُحسم');
    }

    public function test_an_expired_request_is_not_decided_and_its_author_is_told_once(): void
    {
        $this->hubSetting('approval.expire_days', '3');
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->assertSame(now()->addDays(3)->format('Y-m-d') . ' 23:59:59', $ap->expires_at->format('Y-m-d H:i:s'));

        // يومُه الأخير: يُحسم، ومن ينتظر قرارَه يُذكَّر مرّةً
        $this->travelTo($ap->expires_at->copy()->setTime(9, 0));
        $this->assertSame(1, ApprovalLife::lastDay());
        $this->assertSame(0, ApprovalLife::lastDay());
        $this->assertSame(1, HubNotification::where('kind', 'approval_due')->where('user_id', $this->boss->id)->count());
        $this->assertSame(0, HubNotification::where('kind', 'approval_due')->where('user_id', '!=', $this->boss->id)->count(), 'ذُكّر به من لا يُنتظر قرارُه');

        $this->travelTo($ap->expires_at->copy()->addSecond());
        $r = $this->decide($ap, $this->boss);
        $this->assertSame([422, 'expired'], [$r->status, $r->reason]);
        $a = $ap->fresh();
        $this->assertSame(['ملغى', 'expired'], [$a->status, $a->closed_as]);
        $this->assertNull($a->decided_at, 'المنتهي لم يحسمه أحد، فلا يُعدّ حسماً');
        $told = HubNotification::where('user_id', $this->employee->id)->where('text', 'like', '%انتهت مهلةُ طلبك%');
        $this->assertSame(1, $told->count());
        $this->assertSame(0, ApprovalLife::expireDue());
        $this->assertSame('closed', $this->decide($ap, $this->boss, 'reject')->reason);
        $this->assertSame(1, $told->count());
        $this->assertSame(['requested', 'expired', 'refused', 'refused'], $this->actions($ap));
    }

    public function test_the_daily_round_closes_what_expired_and_only_that(): void
    {
        $before = $this->workRequest($this->employee, $this->boss);      // قُدّم قبل ضبط المهلة: لا موعدَ له
        $this->hubSetting('approval.expire_days', '2');
        $late = $this->workRequest($this->employee, $this->boss, ['title' => 'منتهٍ']);
        $this->travel(1)->days();
        $fresh = $this->workRequest($this->employee, $this->boss, ['title' => 'حديث']);
        $done = $this->workRequest($this->employee, $this->boss, ['title' => 'محسوم']);
        $this->assertTrue($this->decide($done, $this->boss)->decided());
        $this->travel(1)->days();
        $this->travelTo(now()->addDay()->setTime(6, 0));
        $this->assertSame(1, ApprovalLife::expireDue(true));
        // وقبل أن تمرّ الجولةُ لا تقول قائمةٌ إنه ينتظر قراراً لا يُقبل بعد
        $this->actingAs($this->boss);
        $this->assertEqualsCanonicalizing([$before->id, $fresh->id], hub_approvals_awaiting($this->boss)->pluck('id')->all());
        $this->assertEqualsCanonicalizing(['شراءُ طابعة', 'حديث'], array_column(\App\Support\Collaboration\Inbox::items($this->boss), 'title'));
        $this->actingAs($this->owner);   // لا يربط أحدٌ حسابَه بملفِّه
        $file = \App\Models\Employee::create(['name' => 'ملفُّ المعتمِد', 'status' => 'نشط', 'user_id' => $this->boss->id]);
        $waits = $this->actingAs($this->owner)->get(route('portal.employee', $file->id))->assertOk()->viewData('approvals');
        $this->assertEqualsCanonicalizing(['شراءُ طابعة', 'حديث'], $waits->pluck('title')->all(), 'وصفحةُ الموظف كذلك');
        $this->artisan('hub:automation')->assertSuccessful();
        $this->assertSame('expired', $late->fresh()->closed_as);
        $this->assertSame('معلّق', $before->fresh()->status);
        $this->assertSame('معلّق', $fresh->fresh()->status);
        $this->assertSame('معتمد', $done->fresh()->status);
    }

    /** إطفاءُ المهلة كان يترك ما خُتم بها يسقط في موعده ولا تقول الشاشةُ لماذا */
    public function test_turning_the_limit_off_frees_what_was_stamped_with_it(): void
    {
        $this->hubSetting('approval.expire_days', '3');
        $ap = $this->workRequest($this->employee, $this->boss);
        $due = $ap->expires_at->copy();
        $says = fn (User $u, string $url) => str_contains((string) $this->actingAs($u)->get($url)->assertOk()->getContent(), $due->format('Y-m-d'));
        $page = route('m.show', ['approvals', $ap->id]);
        $this->assertTrue($says($this->boss, $page) && $says($this->employee, route('portal.me')), 'المقدّمة: الموعدُ معروض');

        $this->hubSetting('approval.expire_days', '0');
        $this->assertFalse($says($this->boss, $page) || $says($this->employee, route('portal.me')), 'موعدٌ لا يسري لا يُعرض');
        $this->travelTo($due->copy()->setTime(9, 0));
        $this->assertSame([0, 0], [ApprovalLife::lastDay(), ApprovalLife::expireDue(true)]);
        $this->assertNotNull($ap->fresh()->expires_at, 'والتجربةُ لا تكتب');

        // فات موعدُه وهي مطفأة: ينتظر قرارَه، والجولةُ ترفع الموعدَ عنه
        $this->travelTo($due->copy()->addDays(9)->setTime(6, 0));
        $this->assertTrue(hub_approvals_awaiting($this->boss)->where('id', $ap->id)->exists());
        $done = $this->workRequest($this->employee, $this->boss, ['title' => 'محسوم', 'expires_at' => $due]);
        $this->assertTrue($this->decide($done, $this->boss)->decided());
        $this->assertSame(0, ApprovalLife::expireDue());
        $this->assertSame([null, 'معلّق'], [$ap->fresh()->expires_at, $ap->fresh()->status]);
        $this->assertNotNull($done->fresh()->expires_at, 'وما حُسم لا يُمسّ');

        // وعودتُها لا تُسقط ما قُدّم قبلها، ولما يُقدَّم بعدها موعدُه
        $this->hubSetting('approval.expire_days', '3');
        $this->assertSame(0, ApprovalLife::expireDue());
        $this->assertNotNull($this->workRequest($this->employee, $this->boss, ['title' => 'بعد عودتها'])->expires_at);
        $this->assertTrue($this->decide($ap, $this->boss)->decided());
    }

    // ── السحب ──

    public function test_the_author_withdraws_while_it_waits_and_no_one_else(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->actingAs($this->boss)->post(route('approvals.withdraw', $ap->id))->assertForbidden();
        $this->assertSame('معلّق', $ap->fresh()->status, 'سحب الطلبَ غيرُ صاحبه');

        $this->actingAs($this->employee)->post(route('approvals.withdraw', $ap->id), ['note' => 'اشتريناها من غيره'])->assertSessionHasNoErrors();
        $a = $ap->fresh();
        $this->assertSame(['ملغى', 'withdrawn', 'اشتريناها من غيره', (string) $this->employee->id], [$a->status, $a->closed_as, $a->closed_note, (string) $a->closed_by]);
        $this->assertNull($a->decided_at);

        $r = $this->decide($ap, $this->boss);
        $this->assertSame([422, 'closed'], [$r->status, $r->reason]);
        $this->assertSame('ملغى', $ap->fresh()->status);

        // وما حُسم لا يُسحب
        $two = $this->workRequest($this->employee, $this->boss, ['title' => 'ثانٍ']);
        $this->assertTrue($this->decide($two, $this->boss)->decided());
        $this->actingAs($this->employee)->post(route('approvals.withdraw', $two->id))->assertStatus(422);
        $this->assertSame('معتمد', $two->fresh()->status);
        $this->assertSame(['requested', 'refused', 'withdrawn', 'refused'], $this->actions($ap));
    }

    /** من لا يصل إلى وحدة الموافقات يجد طلبَه المعلّق في بوّابته ويسحبه منها */
    public function test_an_author_without_the_approvals_module_finds_their_request(): void
    {
        $me = $this->approver('me@test.local', ['matrix' => ['tasks' => ['v' => 1, 'e' => 1]], 'flags' => []]);
        $ap = $this->protectedEdit($me, $this->aTask(), ['title' => 'جديد'], ['title']);
        $this->actingAs($me)->get("/m/approvals/{$ap->id}")->assertForbidden();
        $this->get('/me')->assertOk()->assertSee('طلباتي المعلّقة')->assertSee(route('approvals.withdraw', $ap->id));
        $this->post(route('approvals.withdraw', $ap->id))->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $ap->fresh()->closed_as);
        $this->get('/me')->assertOk()->assertDontSee('طلباتي المعلّقة');
        $this->actingAs($this->employee)->get('/me')->assertDontSee(route('approvals.withdraw', $ap->id));
    }

    /** ما كُتب من نموذج «الموافقات» (`created_by` وحدَه) طلبُ كاتبه، وما كُتب باسم زميلٍ طلبُ زميله لا طلبُ كاتبه */
    public function test_requests_written_from_the_form_are_among_their_writers_own(): void
    {
        $written = $this->workRequest($this->employee, null, ['title' => 'كُتب من النموذج', 'requested_by' => null]);
        $named = $this->workRequest($this->employee, null, ['title' => 'كُتب باسم زميل', 'requested_by' => $this->boss->id]);

        $this->assertSame([$written->id], ApprovalLife::mine($this->employee)->pluck('id')->all());
        $this->assertSame([$named->id], ApprovalLife::mine($this->boss)->pluck('id')->all());
        $this->actingAs($this->employee)->get('/me')->assertOk()->assertSee('كُتب من النموذج')->assertDontSee('كُتب باسم زميل')
            ->assertSee(route('approvals.withdraw', $written->id));
        $this->post(route('approvals.withdraw', $written->id))->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $written->fresh()->closed_as);
    }

    // ── الاستبدال ──

    /** المقيَّدُ بشركةٍ لا تُفتح له صفحةُ طلبٍ بلا شركة: يتابعه ويسحبه من بوّابته، ولا يُساق إلى «غير موجود» */
    public function test_an_author_held_to_a_company_is_not_sent_to_a_page_that_will_not_open(): void
    {
        $co = \App\Models\Company::create(['name_ar' => 'ألف']);
        $this->employee->forceFill(['companies' => [$co->id]])->save();
        $mine = $this->workRequest($this->employee->fresh());
        $page = route('m.show', ['approvals', $mine->id]);
        $this->actingAs($this->employee->fresh())->get($page)->assertNotFound();

        $this->get(route('portal.me'))->assertOk()->assertSee($mine->title)->assertDontSee($page)
            ->assertSee(route('approvals.withdraw', $mine->id));

        hub_notify($this->employee->id, 'approval', 'انتهت مهلةُ طلبك', 'approvals', $mine->id);
        $n = \App\Models\HubNotification::where('user_id', $this->employee->id)->orderByDesc('id')->firstOrFail();
        $this->get(route('notifications.go', $n->id))->assertRedirect(route('notifications.index', ['n' => $n->id]));
        $this->get(route('notifications.index', ['n' => $n->id]))->assertOk()->assertSee('انتهت مهلةُ طلبك')->assertDontSee('class="tk-say" href', false);

        // ومن تُفتح له الصفحةُ يبقى على طريقه
        hub_notify($this->owner->id, 'approval', 'طلبُ موافقة', 'approvals', $mine->id);
        $o = \App\Models\HubNotification::where('user_id', $this->owner->id)->where('record_id', $mine->id)->orderByDesc('id')->firstOrFail();
        $this->actingAs($this->owner)->get(route('notifications.go', $o->id))->assertRedirect($page);
    }

    public function test_a_newer_request_on_the_same_thing_replaces_the_older(): void
    {
        $t = $this->aTask();
        $this->hubSetting('approval.rules', 'tasks:ed');
        $first = $this->protectedEdit($this->employee, $t, ['title' => 'أوّل', 'desc' => 'تفصيل'], ['title', 'desc']);
        $byOther = $this->protectedEdit($this->approver('x@test.local', ['flags' => []]), $t, ['title' => 'لغيره'], ['title']);
        $del = $this->protectedDelete($this->employee, $t);
        $older = $this->protectedEdit($this->employee, $this->aTask(['title' => 'أخرى']), ['title' => 'سجلٌّ آخر'], ['title']);

        $second = $this->protectedEdit($this->employee, $t, ['title' => 'ثانٍ'], ['title']);
        $a = $first->fresh();
        $this->assertSame(['ملغى', 'superseded', (string) $second->id], [$a->status, $a->closed_as, (string) $a->superseded_by]);
        $this->assertSame((string) $first->id, $second->replaced['id']);
        $this->assertSame(['الوصف'], $second->replaced['dropped'], 'ما سقط مع القديم يُقال لصاحبه');
        $this->assertSame('معلّق', $second->fresh()->status);
        foreach ([$byOther, $del, $older] as $keep) $this->assertSame('معلّق', $keep->fresh()->status, 'أُغلق طلبٌ ليس من الشخص والسجل والعملية نفسها');

        // والمستبدَلُ لا يُحسم
        $this->assertSame('closed', $this->decide($first, $this->boss)->reason);
        $this->assertTrue($this->decide($second, $this->boss)->decided());
        $this->assertSame('ثانٍ', $t->fresh()->title);
    }

    public function test_a_request_from_before_the_migration_is_never_replaced(): void
    {
        $t = $this->aTask();
        $old = $this->protectedEdit($this->employee, $t, ['title' => 'قديم'], ['title']);
        \Illuminate\Support\Facades\DB::table('approvals')->where('id', $old->id)->update(['payload_digest' => null]);
        $new = $this->protectedEdit($this->employee, $t, ['title' => 'جديد'], ['title']);
        $this->assertNull($new->replaced);
        $this->assertSame('معلّق', $old->fresh()->status);
    }

    public function test_the_form_says_what_was_replaced(): void
    {
        $this->hubSetting('approval.rules', 'tasks:e');
        $t = $this->aTask();
        $me = $this->approver('me@test.local', ['flags' => []]);
        $send = fn (array $d) => $this->actingAs($me)->put("/m/tasks/{$t->id}", $d + ['title' => 'مهمة', 'projectId' => $t->project_id, 'status' => 'جديدة']);
        $send(['title' => 'أوّل', 'lateReason' => 'تأخّر المورد'])->assertSessionHasNoErrors();
        $send(['title' => 'ثانٍ'])->assertSessionHas('ok', fn ($m) => str_contains($m, 'حلّ محلَّ طلبٍ سابقٍ لك') && str_contains($m, 'لن يُنفَّذ'));
        $this->assertSame(1, Approval::where('record_id', $t->id)->where('status', 'معلّق')->count(), 'تراكم طلبان معلّقان على السجل نفسه');
    }

    // ── استرجاعُ القرار ──

    public function test_a_decision_that_did_nothing_yet_is_taken_back_with_a_reason(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->assertTrue($this->decide($ap, $this->boss, 'reject', ['note' => 'غالٍ'])->decided());

        $this->actingAs($this->approver('other@test.local'))->post(route('approvals.takeback', $ap->id), ['reason' => 'رأيي غيرُ ذلك'])->assertForbidden();
        $this->assertSame('مرفوض', $ap->fresh()->status, 'استرجع القرارَ من لم يتّخذه');
        $this->actingAs($this->boss)->post(route('approvals.takeback', $ap->id), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('reason_required', ApprovalLife::takeBack((string) $ap->id, $this->boss, ' ')->reason);
        $this->assertSame('مرفوض', $ap->fresh()->status);

        $this->post(route('approvals.takeback', $ap->id), ['reason' => 'وصل عرضٌ أقلّ'])->assertSessionHasNoErrors();
        $a = $ap->fresh();
        $this->assertSame('معلّق', $a->status);
        $this->assertNull($a->decided_at);
        $this->assertNull($a->decided_by);
        $this->assertNull($a->decision_note);
        $this->assertSame(1, HubNotification::where('user_id', $this->employee->id)->where('text', 'like', '%استُرجع القرار%وصل عرضٌ أقلّ%')->count());
        $this->assertSame('وصل عرضٌ أقلّ', ApprovalEvent::where('approval_id', $ap->id)->where('action', 'taken_back')->value('note'));
        $this->assertTrue($this->decide($ap, $this->boss)->decided());
    }

    public function test_what_was_executed_or_built_upon_is_not_taken_back_and_says_why(): void
    {
        $why = function (Approval $ap, string $reason): void {
            $was = $ap->fresh()->status;
            $r = ApprovalLife::takeBack((string) $ap->id, $this->boss, 'أخطأتُ في الحسم');
            $this->assertSame($reason, $r->reason);
            $this->assertGreaterThanOrEqual(400, $r->status);
            $this->assertSame($was, $ap->fresh()->status);
        };
        $t = $this->aTask();
        $run = $this->protectedEdit($this->employee, $t, ['title' => 'منفَّذ'], ['title']);
        $this->assertTrue($this->decide($run, $this->boss)->decided());
        $why($run, 'was_executed');
        $this->assertSame('منفَّذ', $t->fresh()->title);
        $this->assertStringContainsString('نُفّذ هذا الطلب لحظةَ اعتماده', (string) $this->get("/m/approvals/{$run->id}")->getContent());

        $signed = $this->workRequest($this->employee, $this->boss);
        $this->assertTrue($this->decide($signed, $this->boss)->decided());
        SignRequest::create(['title' => 'محضر', 'body' => 'نص', 'token' => Str::random(48), 'pass' => 'x', 'verify_code' => 'LYN-' . Str::upper(Str::random(8)),
            'doc_hash' => hash('sha256', 'نص'), 'mode' => 'مفرد', 'status' => 'وُقّع', 'link_module' => 'approvals', 'link_id' => $signed->id, 'created_by' => $this->boss->id]);
        $why($signed, 'signed');

        $paid = $this->workRequest($this->employee, $this->boss);
        $this->assertTrue($this->decide($paid, $this->boss)->decided());
        $this->travel(5)->minutes();
        Attachment::create(['module' => 'approvals', 'record_id' => $paid->id, 'disk' => 'local', 'path' => 'x/receipt.pdf', 'original_name' => 'receipt.pdf', 'size' => 10]);
        $why($paid, 'papers_after');

        $why($this->workRequest($this->employee, $this->boss), 'not_decided');
    }

    // ── تغيّرُه بعد القرار ──

    public function test_a_change_after_the_decision_reopens_only_when_the_setting_says_so(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->assertTrue($this->decide($ap, $this->boss)->decided());
        $edit = function (int $amount) use ($ap): Approval {
            $this->actingAs($this->employee);
            $ap->fresh()->forceFill(['amount' => $amount])->save();

            return $ap->fresh();
        };
        $a = $edit(2000);
        $this->assertSame('معتمد', $a->status, 'الافتراضُ سلوكُ اليوم: التعديلُ يُسجَّل ولا يعيد الاعتماد');
        $this->assertSame((string) $this->boss->id, (string) $a->decided_by);

        $this->hubSetting('approval.reopen_on_change', '1');
        $a = $edit(3000);
        $this->assertSame('معلّق', $a->status);
        $this->assertNull($a->decided_at);
        $this->assertSame(['requested', 'approved', 'amended', 'amended', 'reopened'], $this->actions($ap));
        $this->assertSame(1, HubNotification::where('user_id', $this->boss->id)->where('text', 'like', '%عاد إلى الانتظار%')->count());
        // وعمليةٌ محميّةٌ نُفّذت لا تعود
        $run = $this->protectedEdit($this->employee, $this->aTask(), ['title' => 'منفَّذ'], ['title']);
        $this->assertTrue($this->decide($run, $this->boss)->decided());
        $this->actingAs($this->owner);
        $run->fresh()->forceFill(['reason' => 'تعديلٌ لاحق'])->save();
        $this->assertSame('معتمد', $run->fresh()->status);
    }

    /** المرفقُ من المحتوى: حذفُ ما قرأه من حسمه تغيّرٌ في ما حُسم، وما يُرفق بعد القرار (كإيصال الصرف) ليس كذلك */
    public function test_removing_a_paper_the_approver_read_reopens_only_when_the_setting_says_so(): void
    {
        $paper = fn (Approval $ap, string $what) => Attachment::create(['module' => 'approvals', 'record_id' => $ap->id, 'disk' => 'local', 'path' => 'x/' . $what . '.pdf',
            'original_name' => $what . '.pdf', 'size' => 10, 'checksum' => hash('sha256', $what)]);
        $say = 'تغيّر محتوى هذا الطلب بعد قراره';
        $page = fn (Approval $ap) => (string) $this->actingAs($this->boss)->get(route('m.show', ['approvals', $ap->id]))->assertOk()->getContent();
        foreach (['0', '1'] as $on) {
            $this->hubSetting('approval.reopen_on_change', $on);
            $ap = $this->workRequest($this->employee, $this->boss, ['title' => 'بمرفق ' . $on]);
            $read = $paper($ap, 'invoice');
            $this->assertTrue($this->decide($ap, $this->boss)->decided());
            $this->assertStringNotContainsString($say, $page($ap));
            $this->travel(1)->minutes();

            $this->actingAs($this->employee);
            $late = $paper($ap, 'receipt');
            $this->assertSame('معتمد', $ap->fresh()->status, 'إيصالٌ بعد القرار لا يعيده');
            $this->assertStringContainsString($say, $page($ap), 'ويُقال إنّ في الطلب غيرَ ما حُسم');
            $this->actingAs($this->employee);
            $late->delete();
            $this->assertSame('معتمد', $ap->fresh()->status);
            $this->assertStringNotContainsString($say, $page($ap), 'وحذفُه يعيده كما حُسم');

            $this->actingAs($this->employee);
            $read->delete();
            $a = $ap->fresh();
            $this->assertSame($on === '1' ? ['معلّق', null] : ['معتمد', (string) $this->boss->id], [$a->status, $a->decided_by], $on);
            $this->assertStringContainsString($on === '1' ? 'اعتماد' : $say, $page($ap));
            $this->assertSame((int) $on, HubNotification::where('user_id', $this->boss->id)->where('record_id', $ap->id)->where('text', 'like', '%عاد إلى الانتظار%')->count());
        }

        // والعمليةُ المحمية نُفّذت، فلا يعيدها حذفُ مرفق
        $run = $this->protectedEdit($this->employee, $this->aTask(), ['title' => 'منفَّذ'], ['title']);
        $f = $paper($run, 'why');
        $this->assertTrue($this->decide($run, $this->boss)->decided());
        $this->travel(1)->minutes();
        $f->delete();
        $this->assertSame('معتمد', $run->fresh()->status);
    }

    /** ومعلّقٌ سبق الهجرة لا بصمةَ له: مرفقٌ يُضاف إليه لا يختمها ولا يمسّه، ويُحسم كما كان */
    public function test_a_paper_does_not_stamp_a_request_older_than_the_fingerprint(): void
    {
        $old = $this->workRequest($this->employee, $this->boss);
        \Illuminate\Support\Facades\DB::table('approvals')->where('id', $old->id)->update(['payload_digest' => null]);
        $was = [null, (int) $old->fresh()->version, $this->actions($old)];
        Attachment::create(['module' => 'approvals', 'record_id' => $old->id, 'disk' => 'local', 'path' => 'x/late.pdf',
            'original_name' => 'late.pdf', 'size' => 10, 'checksum' => hash('sha256', 'late')]);
        $this->assertSame($was, [$old->fresh()->payload_digest, (int) $old->fresh()->version, $this->actions($old)]);
        $this->assertTrue($this->decide($old, $this->boss)->decided());
    }

    /** استُرجع قرارُه فعاد معلّقاً: نسختُه من يوم كان معتمداً تعيد ما كتبه صاحبُه، لا القرار */
    public function test_restoring_a_version_from_when_it_was_approved_does_not_approve_it(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->assertTrue($this->decide($ap, $this->boss)->decided());
        $was = (int) $ap->fresh()->version;
        $this->assertSame('معتمد', \App\Models\RecordVersion::where('module', 'approvals')->where('record_id', $ap->id)->where('version', $was)->orderBy('id')->firstOrFail()->snapshot['status'], 'المقدّمة');
        $this->assertSame('taken_back', ApprovalLife::takeBack($ap->id, $this->boss, 'قرأتُ غيرَ المرفق')->code);

        $this->actingAs($this->owner)->post(route('m.version.restore', ['approvals', $ap->id, $was]));
        $this->assertSame(['معلّق', null, true], [$ap->fresh()->status, $ap->fresh()->decided_at, $ap->fresh()->isPending()]);
    }

    /** وما اعتُمد يبقى كما اعتُمد: النسخةُ الأقدمُ لا تضع مبلغَها تحت القرار */
    public function test_restoring_an_old_version_does_not_change_what_was_approved(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss, ['amount' => 100]);
        $was = (int) $ap->version;
        $ap->update(['amount' => 250]);
        $restore = fn () => $this->actingAs($this->owner)->post(route('m.version.restore', ['approvals', $ap->id, $was]));
        $restore();
        $this->assertEquals(100, $ap->fresh()->amount, 'المقدّمة: المعلّقُ تُستعاد نسخُه');

        $ap->fresh()->update(['amount' => 250]);
        $this->assertTrue($this->decide($ap, $this->boss)->decided());
        $restore();
        $this->assertSame([250.0, 'معتمد'], [(float) $ap->fresh()->amount, $ap->fresh()->status]);
    }

    /** ما حُسم قبل الهجرة لا سطرَ له في السيرة: لو أُعيد إلى الانتظار لضاع من حسمه ومتى */
    public function test_what_was_decided_before_the_migration_stays_as_it_was_decided(): void
    {
        foreach (['approve', 'reject'] as $what) {
            $ap = $this->workRequest($this->employee, $this->boss);
            $this->assertTrue($this->decide($ap, $this->boss, $what, ['note' => 'غالٍ'])->decided());
            \Illuminate\Support\Facades\DB::table('approvals')->where('id', $ap->id)->update(['payload_digest' => null, 'decided_digest' => null]);
            ApprovalEvent::query()->toBase()->where('approval_id', $ap->id)->delete();
            $was = $ap->fresh();
            $same = function () use ($ap, $was, $what): void {
                $now = $ap->fresh();
                $this->assertSame([$was->status, (string) $was->decided_by, (string) $was->decided_at, $was->decision_note],
                    [$now->status, (string) $now->decided_by, (string) $now->decided_at, $now->decision_note], $what);
            };

            foreach ([$this->boss, $this->owner] as $by) {
                $this->actingAs($by);
                $r = ApprovalLife::takeBack((string) $ap->id, $by, 'أخطأتُ في الحسم');
                $this->assertSame([422, 'decided_before'], [$r->status, $r->reason], $what);
                $same();
            }
            $page = (string) $this->actingAs($this->boss)->get("/m/approvals/{$ap->id}")->assertOk()->getContent();
            $this->assertStringNotContainsString(route('approvals.takeback', $ap->id), $page, 'زرٌّ لا يعمل');

            $this->hubSetting('approval.reopen_on_change', '1');
            $this->actingAs($this->employee);
            $ap->fresh()->forceFill(['amount' => 9000])->save();
            $same();
            $this->hubSetting('approval.reopen_on_change', '0');
        }
    }

    // ── السيرة ──

    public function test_every_step_and_refused_attempt_is_recorded_and_stays(): void
    {
        $ap = $this->workRequest($this->employee, $this->boss);
        $this->decide($ap, $this->employee);                                                  // ليس معتمِداً
        $this->decide($ap, $this->approver('other@test.local'));                              // ليس من ينتظره
        $this->decide($ap, $this->boss, 'approve', ['seen' => 99]);
        $this->assertTrue($this->decide($ap, $this->boss)->decided());
        $this->decide($ap, $this->boss, 'reject');
        $this->assertSame(['requested', 'refused', 'refused', 'refused', 'approved', 'refused'], $this->actions($ap));
        $this->assertSame(['not_approver', 'not_waiting', 'seen_version', 'already_decided'],
            ApprovalEvent::where('approval_id', $ap->id)->where('action', 'refused')->orderBy('id')->pluck('reason')->all());

        $e = ApprovalEvent::where('approval_id', $ap->id)->orderBy('id')->firstOrFail();
        $e->action = 'approved';
        $e->save();
        $e->delete();
        $this->assertSame('requested', ApprovalEvent::where('approval_id', $ap->id)->orderBy('id')->value('action'), 'عُدّل سطرٌ في السيرة أو حُذف');

        // المحاولاتُ المرفوضةُ وأصحابُها لمن يعتمد أو يدقّق، لا لصاحب الطلب
        $this->assertStringContainsString('محاولةٌ رُفضت', (string) $this->actingAs($this->boss)->get("/m/approvals/{$ap->id}")->getContent());
        $this->assertStringNotContainsString('محاولةٌ رُفضت', (string) $this->actingAs($this->employee)->get("/m/approvals/{$ap->id}")->getContent());
    }
}
