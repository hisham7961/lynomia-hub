<?php

namespace Tests\Feature\Platform;

use App\Models\Approval;
use App\Models\ContractApprovalStep;
use App\Models\ContractSigner;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Collaboration\Inbox;
use App\Support\Documents\ContractApprovals;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\TwoPeople;
use App\Support\Workforce\LeaveDecision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/**
 * **من يدخل الحسابَ؟** صاحبُه، ومن وضع كلمتَه، ومن كتب بريدَه، ومن يدخل حسابَ هذين. فإن دخل الحسابين واحدٌ
 * فليسا شخصين، ولا يأخذان خطوتين في سلسلةٍ واحدة (D-035، بعد المراجعة ٢٠).
 */
class OneHandTwoAccountsTest extends TestCase
{
    use InteractsWithMobileAuth, MakesApprovals;

    private const OWN = 'Chosen-Alone-2!x';

    private User $admin;

    private User $a;

    private User $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->admin = $this->approver('admin@test.local', ['flags' => ['approve' => 1, 'users' => 1]]);
        [$this->a, $this->b] = [$this->approver('a@test.local'), $this->approver('b@test.local')];
    }

    /** وضع كلمةَ غيره، وصاحبُها لم يبدّلها */
    private function knows(User $by, User ...$whose): void
    {
        foreach ($whose as $u) $u->forceFill(['password_set_by' => $by->id])->saveQuietly();
    }

    private function why(User $u, User ...$others): ?string
    {
        return TwoPeople::oneOf($u->fresh(), array_map(fn (User $o) => (string) $o->id, array_values($others)));
    }

    /** يختار كلمتَه من ملفّه */
    private function choosesInside(User $u, string $was = 'Secret!2026x', string $to = self::OWN): void
    {
        $this->actingAs($u->fresh())->put('/profile/password', ['current' => $was, 'password' => $to, 'password_confirmation' => $to])->assertSessionHasNoErrors();
    }

    /** يفتح رابطَ «نسيت كلمة المرور» الذي وصل بريدَ الثاني */
    private function byLink(string $to): void
    {
        auth()->logout();
        $this->flushSession();
        $u = $this->b->fresh();
        $this->post(route('password.update'), ['token' => Password::broker()->createToken($u), 'email' => $u->email, 'password' => $to, 'password_confirmation' => $to])->assertRedirect(route('login'));
    }

    private function writesMail(User $by, User $of, string $mail): void
    {
        $this->actingAs($by->fresh())->put(route('users.update', $of), ['name' => $of->name, 'email' => $mail, 'role_id' => $of->role_id, 'status' => $of->status])->assertSessionHasNoErrors();
        $of->refresh();
        $this->assertSame($mail, $of->email);
    }

    // ── من يدخل الحسابين؟ ──

    public function test_a_third_person_who_knows_both_passwords_makes_them_one(): void
    {
        $this->assertNull($this->why($this->a, $this->b));
        $this->knows($this->admin, $this->a, $this->b);
        $this->assertSame(['one_hand', 'one_hand'], [$this->why($this->a, $this->b), $this->why($this->b, $this->a)]);

        // ولا يهمّ أن يكون الثالثُ مالكَ النظام: القرارُ باسم غيره
        $this->knows($this->owner, $this->a, $this->b);
        $this->assertSame('one_hand', $this->why($this->a, $this->b));

        // ويكفي أن يبدّلها أحدُهما
        $this->knows($this->admin, $this->a, $this->b);
        $this->choosesInside($this->a);
        $this->assertNull($this->why($this->a, $this->b));
        $this->assertNull($this->why($this->b, $this->a));
    }

    /** يدخل حسابَ من وضع كلمةَ غيره، فيدخل حسابَ ذلك الغير */
    public function test_a_hand_reaches_through_an_account_in_between(): void
    {
        $c = $this->approver('c@test.local');
        $this->knows($this->a, $c);
        $this->knows($c, $this->b);
        $this->assertSame(['one_hand', 'one_hand'], [$this->why($this->a, $this->b), $this->why($this->b, $this->a)]);
        // وحلقةٌ من ثلاثةٍ لا تدور بلا نهاية
        $this->knows($this->b, $this->a);
        $this->assertSame('they_set_your_password', $this->why($this->a, $this->b));
        // ومن حُذف حسابُه ما زال يعرفها، فالطريقُ عبره باقٍ
        $this->a->forceFill(['password_set_by' => null])->saveQuietly();
        $c->delete();
        $this->assertSame('one_hand', $this->why($this->b, $this->a));
    }

    public function test_who_wrote_the_address_gets_the_link_to_a_new_password(): void
    {
        // حرفٌ كبيرٌ ليس صندوقاً آخر، وبريدُه الذي كتبه بنفسه ليس لغيره
        $this->writesMail($this->admin, $this->b, 'B@test.local');
        $this->assertNull($this->b->email_set_by);
        $this->writesMail($this->admin, $this->b, 'admin.second@test.local');
        $this->assertSame(['you_wrote_their_address', 'they_wrote_your_address'], [$this->why($this->admin, $this->b), $this->why($this->b, $this->admin)]);
        $this->assertNull($this->why($this->a, $this->b), 'ومن سواه شخصٌ ثانٍ');

        // كلمةٌ من الرابط الذي وصل ذلك البريدَ لا تزيل أثرَ من كتبه
        $this->byLink(self::OWN);
        $this->assertSame((string) $this->admin->id, $this->b->refresh()->password_link_by);
        $this->assertSame('you_wrote_their_address', $this->why($this->admin, $this->b));

        // ومن داخل حسابه تزيله
        $this->choosesInside($this->b, self::OWN, 'Chosen-Again-3!x');
        $this->assertNull($this->why($this->admin, $this->b));
        $this->assertNotNull($this->b->refresh()->email_settled_at);

        // وبريدٌ آخرُ بعد ذلك يبدأ من جديد
        $this->writesMail($this->admin, $this->b, 'admin.third@test.local');
        $this->assertSame('you_wrote_their_address', $this->why($this->admin, $this->b));
    }

    /** اختار كلمتَه من داخله، ثم فتح من كتب البريدَ رابطاً جديداً: عاد من يدخله */
    public function test_a_link_opened_after_they_chose_their_own_counts_again(): void
    {
        $this->writesMail($this->admin, $this->b, 'admin.second@test.local');
        $this->choosesInside($this->b);
        $this->assertNull($this->why($this->admin, $this->b));
        $this->byLink('By-The-Link-4!x');
        $this->assertSame('you_wrote_their_address', $this->why($this->admin, $this->b));
    }

    public function test_every_reason_is_a_sentence_that_says_the_way_out(): void
    {
        foreach (['they_wrote_your_address', 'you_wrote_their_address', 'one_hand', 'step_one_person'] as $k) {
            $this->assertStringContainsString('من ملف', ApprovalWords::of($k), $k);
            $this->assertStringContainsString('فلا تُعدّان شخصين', str_replace('لا تُعدّان شخصين:', 'فلا تُعدّان شخصين', ApprovalWords::of($k)), $k);
        }
    }

    // ── السلسلة ──

    private function chained(User ...$steps): Approval
    {
        $this->hubSetting('approval.chain_ordered', '1');
        $this->actingAs($this->employee);

        return Approval::create(['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $this->employee->id,
            'chain' => array_map(fn (User $u) => (string) $u->id, array_values($steps))])->refresh();
    }

    public function test_two_accounts_of_one_hand_do_not_take_two_steps(): void
    {
        $ap = $this->chained($this->a, $this->b);
        $this->knows($this->admin, $this->a, $this->b);
        $this->actingAs($this->a->fresh())->post(route('approvals.approve', $ap->id))->assertRedirect();
        $this->assertSame((string) $this->b->id, $ap->refresh()->turn_id);

        // لا يوافق، ويُقال له لماذا قبل أن يجرّب
        $this->actingAs($this->b->fresh())->post(route('approvals.approve', $ap->id))->assertForbidden();
        $this->assertTrue($ap->refresh()->isPending());
        $this->get("/m/approvals/{$ap->id}")->assertOk()->assertSee('أنت ومن وافق على خطوةٍ قبلك')->assertDontSee(route('approvals.approve', $ap->id))->assertSee(route('approvals.reject', $ap->id));
        $card = $this->getJson("/api/mobile/v1/approvals/{$ap->id}", $this->bearer($this->mobileLogin($this->b, 'inst-step-b')['access_token']))->assertOk()->json('data.approval');
        $this->assertSame([false, true, false], [$card['can_decide'], $card['can_reject'], $card['chain']['steps'][1]['able']]);
        $this->assertStringContainsString('أنت ومن وافق', (string) $card['chain']['blocked']);

        // فيُنادى مالكُ النظام، ويظهر في قوائمه كلِّها، ويأخذ الخطوة
        $this->assertSame([(string) $this->owner->id], ApprovalChain::waited($ap));
        $this->flushHeaders();
        $this->app->forgetScopedInstances();
        $this->actingAs($this->owner);
        $this->assertContains((string) $ap->id, hub_approvals_awaiting($this->owner)->pluck('id')->map('strval')->all());
        $this->assertTrue(collect(Inbox::items($this->owner))->where('kind', 'approval')->contains(fn ($x) => str_contains((string) $x['url'], (string) $ap->id)));
        $this->assertContains((string) $ap->id, $this->get(route('portal.me'))->assertOk()->viewData('approvals')->pluck('id')->map('strval')->all());
        $this->post(route('approvals.approve', $ap->id), ['seen_step' => 2])->assertRedirect();
        $this->assertSame('معتمد', $ap->refresh()->status);
    }

    public function test_a_step_is_theirs_again_once_they_choose_their_own(): void
    {
        $ap = $this->chained($this->a, $this->b);
        $this->knows($this->admin, $this->a, $this->b);
        $this->actingAs($this->a->fresh())->post(route('approvals.approve', $ap->id));
        $this->choosesInside($this->b);
        $this->assertSame([(string) $this->b->id], ApprovalChain::waited($ap->refresh()));
        $this->actingAs($this->b->fresh())->post(route('approvals.approve', $ap->id))->assertRedirect();
        $this->assertSame('معتمد', $ap->refresh()->status);

        // والرفضُ لا يُجيز شيئاً: يرفض من لا يوافق
        $this->knows($this->admin, $this->a, $this->b);
        $no = $this->chained($this->a, $this->b);
        $this->actingAs($this->a->fresh())->post(route('approvals.approve', $no->id));
        $this->actingAs($this->b->fresh())->post(route('approvals.reject', $no->id), ['note' => 'لا حاجة'])->assertRedirect();
        $this->assertSame('مرفوض', $no->refresh()->status);
    }

    public function test_signing_does_not_take_the_second_step_of_one_hand(): void
    {
        $ap = $this->chained($this->a, $this->b);
        $this->knows($this->admin, $this->a, $this->b);
        $req = SignRequest::create(['title' => 'وثيقةُ الطلب', 'link_module' => 'approvals', 'link_id' => $ap->id, 'mode' => 'متوازٍ', 'body' => 'نص', 'pass' => 'x',
            'token' => Str::random(48), 'verify_code' => Str::random(10), 'doc_hash' => hash('sha256', 'نص'), 'status' => 'وُقّع']);
        foreach ([$this->a, $this->b] as $i => $u) ContractSigner::create(['request_id' => $req->id, 'name' => $u->name, 'email' => $u->email, 'role' => 'موقّع', 'order' => $i + 1, 'status' => 'وُقّع', 'token' => Str::random(48)]);
        ApprovalService::bySignature($req, 'approve');
        $this->assertSame([true, (string) $this->b->id], [$ap->refresh()->isPending(), $ap->turn_id], 'أخذ توقيعُ الثاني خطوةً ومن وقّعها وقّع الأولى');
        $r = ApprovalService::bySignature($req, 'approve');
        $this->assertSame([403, 'signer_one_person'], [$r->status, $r->reason]);
    }

    /** أربعون طلباً واقفاً بكلفة أربعة: الأيدي تُسأل مرّةً للقائمة كلِّها */
    public function test_what_is_stuck_asks_who_enters_once_for_the_whole_list(): void
    {
        $this->knows($this->admin, $this->a, $this->b);
        $this->hubSetting('approval.chain_ordered', '1');
        $make = function (int $n) {
            foreach (range(1, $n) as $i) {
                $this->actingAs($this->a);
                Approval::create(['title' => "طلب {$i}", 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $this->a->id, 'chain' => [(string) $this->b->id]]);
            }
        };
        $ask = function (): array {
            [$n, $on] = [0, true];
            DB::listen(function () use (&$n, &$on) { if ($on) $n++; });
            $count = hub_approvals_awaiting($this->owner)->count();
            $on = false;

            return [$count, $n];
        };
        $make(4);
        $this->app->forgetScopedInstances();
        $ask();
        [$few, $cost] = $ask();
        $make(36);
        $this->assertSame([4, 40], [$few, $ask()[0]]);
        $this->assertSame($cost, $ask()[1]);
    }

    // ── ما لا يسأل بعد ──

    /**
     * الإجازةُ ومرحلةُ العقد لا تسألان «أشخصان هما؟»: لم يُطلب ذلك فيهما، وإضافتُه قرارُ مالك النظام. يُكتب هنا ما هو
     * اليومَ كي لا يُظنّ غيرُه.
     */
    public function test_a_leave_and_a_contract_stage_do_not_ask_yet(): void
    {
        $this->knows($this->admin, $this->a);
        $emp = Employee::create(['name' => 'موظف', 'status' => 'نشط', 'user_id' => $this->a->id]);
        $leave = LeaveRequest::create(['emp_id' => $emp->id, 'type' => 'سنوية', 'date_from' => '2026-12-01', 'date_to' => '2026-12-02', 'days' => 2, 'status' => 'مقدّم']);
        $this->assertSame('you_set_their_password', $this->why($this->admin, $this->a));
        $this->assertTrue(LeaveDecision::mayDecideOn($this->admin->fresh(), $leave));

        $step = new ContractApprovalStep(['approver_id' => $this->admin->id, 'status' => 'بانتظار']);
        $this->assertTrue(ContractApprovals::canDecide($this->admin->fresh(), $step));
    }
}
