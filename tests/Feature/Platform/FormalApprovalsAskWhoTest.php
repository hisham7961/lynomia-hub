<?php

namespace Tests\Feature\Platform;

use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\Decision;
use App\Models\PayrollRun;
use App\Models\Purchase;
use App\Models\ScoreWeight;
use App\Models\User;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Weights;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Written;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Planning\PlanningCase;
use Tests\Support\AsksWhoIsThere;
use Tests\Support\MakesApprovals;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Access/ReauthenticationTest.php وحارسُ `reauth` على مسارات الاعتماد.
 *
 * **كلُّ اعتمادٍ رسميّ يسأل صاحبَه من هو قبل أن يُكتب**: جهازٌ تُرك مفتوحاً لا يعتمد خطةً ولا موازنة. ومن لا يملك
 * الاعتماد يُقال له ذلك أوّلاً، ولا يُطلب منه رمزٌ ثم يُردّ.
 */
class FormalApprovalsAskWhoTest extends PlanningCase
{
    use AsksWhoIsThere, InteractsWithMobileAuth, MakesApprovals;


    public function test_a_budget(): void
    {
        $this->sales([1000, 1000, 1000, 1000, 1000, 1000, 1000, 1000]);
        [$writer, $boss] = [$this->planner(), $this->planner(null, ['approve' => 1])];
        $k = ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01'];
        $months = array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '1000']);
        BudgetPlan::save($writer, $this->co->id, Basis::SALES, '2026-01', 'KWD', $months, null, '');
        $b = Budget::where('basis', Basis::SALES)->firstOrFail();
        BudgetPlan::submit($writer, $b, BudgetPlan::fingerprint($b, BudgetPlan::open($b)));

        $this->asksWho($boss, $writer, route('companyoutlook.budget.decide'), $k + ['seen' => BudgetPlan::fingerprint($b, BudgetPlan::open($b))],
            fn () => BudgetVersion::where('budget_id', $b->id)->value('state'), BudgetVersion::SUBMITTED, BudgetVersion::APPROVED);
    }

    public function test_a_decision_and_the_weights_it_is_read_by(): void
    {
        $this->actingAs($this->owner);
        $d = Decision::create(['title' => 'افتتاح فرع', 'reason' => 'الطلب يزيد', 'exec_id' => $this->employee->id, 'owner_id' => $this->owner->id]);
        $to = route('decisions.case', $d->id);
        $this->post($to, ['do' => 'option', 'name' => 'فرع في الشمال', 'gain' => '900', 'worst' => '10', 'cash_need' => '100', 'law' => 'clear', 'goals' => 'serves', 'ability' => 'enough', 'reaction' => 'none',
            'risk' => 'تأخر', 'risk_likelihood' => 'low', 'risk_effect' => 'low'])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'plan', 'cash_available' => '1000', 'measure' => 'الإيراد', 'measure_unit' => 'د.ك', 'expected_value' => '200', 'review_on' => '2026-12-01'])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'choose', 'option' => DecisionCase::current($d->id)->options->last()->id, 'why' => 'أقرب'])->assertSessionHasNoErrors();
        $reader = $this->reader([], ['decisions' => ['v' => 1]]);
        $this->asksWho($this->owner, $reader, $to, ['do' => 'agree'], fn () => DecisionCase::current($d->id)->state, 'draft', 'agreed');

        $second = $this->approver('second@test.local');
        foreach ([[route('decisions.weights'), Weights::MODEL, Criteria::WEIGHTS], [route('opportunities.weights'), ChanceScore::MODEL, ChanceScore::WEIGHTS]] as [$url, $model, $weights]) {
            CompanyFeatures::set($this->owner, PlanAccess::FEATURE, (string) $this->co->id, true, 'تجربة');
            $one = Weights::propose($this->owner, $weights, 'تجربة', $model);
            $this->asksWho($second, $this->owner, $url, ['id' => $one->id, 'do' => 'approve'], fn () => ScoreWeight::whereKey($one->id)->value('state'), 'proposed', 'in_force');
        }
    }

    public function test_a_written_procedure(): void
    {
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $this->co->id, true, 'تجربة');
        $m = ['policies' => ['v' => 1, 'a' => 1, 'e' => 1, 'approve' => 1]];
        [$writer, $second] = [$this->planner(matrix: $m), $this->planner(matrix: $m)];
        $p = \App\Models\Policy::create(['title' => 'إقفال الشهر', 'cat' => Written::PROCEDURE, 'status' => 'مسودة', 'company_id' => $this->co->id]);
        $to = route('compliance.written', $p->id);
        $this->actingAs($writer)->post($to, ['do' => 'write', 'body' => 'الخطوة الأولى'])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'send'])->assertSessionHasNoErrors();

        $this->asksWho($second, $writer, $to, ['do' => 'approve', 'seen' => Written::versions($p)->first()->seen()], fn () => Written::versions($p)->first()->state, 'waiting', 'in_force');
    }

    /** اعتمادُ Hub اليوميّ كما كان، ما لم يطلب المالكُ غيرَ ذلك */
    public function test_everyday_approvals_ask_only_where_the_owner_wants_it(): void
    {
        $boss = $this->approver('boss@test.local');
        $order = fn () => Purchase::create(['doc_no' => 'PO-' . uniqid(), 'status' => 'بانتظار الاعتماد', 'amount' => 100, 'date' => now()->toDateString()]);
        $run = function () {
            $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-07', 'status' => 'مسودة']);
            $this->actingAs($this->owner)->post(route('payroll.act', $run->id), ['do' => 'generate'])->assertRedirect();

            return $run;
        };
        \App\Models\Employee::create(['name' => 'موظف', 'status' => 'نشط', 'salary' => 500]);

        $a = $this->workRequest($this->employee, $boss);
        $this->actingAs($boss)->post(route('approvals.approve', $a->id))->assertRedirect();
        $this->assertSame('معتمد', $a->refresh()->status);
        $this->post(route('purchases.act', ($p = $order())->id), ['do' => 'approve'])->assertRedirect();
        $this->assertSame('معتمد', $p->refresh()->status);

        $this->hubSetting('approval.stepup', '1');
        $a = $this->workRequest($this->employee, $boss);
        [$p, $r] = [$order(), $run()];
        foreach ([[route('approvals.approve', $a->id), [], $a, 'معلّق'], [route('purchases.act', $p->id), ['do' => 'approve'], $p, 'بانتظار الاعتماد'], [route('payroll.act', $r->id), ['do' => 'approve'], $r, 'مسودة']] as [$url, $in, $row, $was]) {
            $this->forgetIdentity();
            $this->actingAs($boss)->from('/')->post($url, $in)->assertRedirectContains('/stepup');
            $this->assertSame($was, $row->refresh()->status);
            $this->identityConfirmed()->actingAs($boss)->post($url, $in)->assertRedirect();
            $this->assertSame('معتمد', $row->refresh()->status);
        }
        // ومن لا يعتمد يُردّ قبل أن يُسأل، والرفضُ لا يحتاج تأكيداً. وما حُسم يُقال إنه حُسم، ولا تُطلب له كلمةُ مرور
        $this->forgetIdentity();
        foreach ([[route('approvals.approve', $a->id), []], [route('purchases.act', $p->id), ['do' => 'approve']], [route('payroll.act', $r->id), ['do' => 'approve']]] as [$url, $in]) $this->actingAs($boss)->from('/')->post($url, $in)->assertStatus(422);
        $b = $this->workRequest($this->owner, $boss);
        $this->actingAs($this->employee)->post(route('approvals.approve', $b->id))->assertForbidden();
        $this->actingAs($boss)->post(route('approvals.reject', $b->id), ['note' => 'لا'])->assertRedirect();
        $this->assertSame('مرفوض', $b->refresh()->status);
    }

    public function test_the_phone_asks_in_its_own_way(): void
    {
        $this->hubSetting('approval.stepup', '1');
        $boss = $this->approver('boss@test.local');
        $a = $this->workRequest($this->employee, $boss);
        $this->flushSession();
        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($boss, 'inst-stepup-000001')['access_token']);

        $this->withHeaders($h)->postJson("/api/mobile/v1/approvals/{$a->id}/approve")->assertStatus(428)->assertJsonPath('code', 'STEP_UP_REQUIRED')
            ->assertJsonPath('details.purpose', 'action:approvals:approve');
        $this->assertSame('معلّق', $a->refresh()->status);
        $this->withHeaders($h)->postJson('/api/mobile/v1/auth/step-up', ['purpose' => 'action:approvals:approve', 'credential' => 'Secret!2026x'])->assertOk();
        $this->withHeaders($h)->postJson("/api/mobile/v1/approvals/{$a->id}/approve")->assertOk();
        $this->assertSame('معتمد', $a->refresh()->status);
    }

    /** وراية الاعتماد وحدَها لا تكفي ليُسأل: من لا يعتمد هذا الطلبَ بعينه، وما حُسم، يُقال له قبل أن تُطلب كلمةُ مروره. من البابين */
    public function test_who_may_not_approve_this_one_is_told_before_he_is_asked(): void
    {
        $this->hubSetting('approval.stepup', '1');
        [$boss, $other] = [$this->approver('boss@test.local'), $this->approver('other@test.local')];
        $his = $this->workRequest($boss, $other);
        $done = $this->workRequest($this->employee, $boss);
        \App\Support\Platform\ApprovalService::decide($done->id, 'approve', $boss);
        $open = $this->workRequest($this->employee, $boss);
        $refused = fn (string $id) => \Illuminate\Support\Facades\DB::table('approval_events')->where('approval_id', $id)->where('action', \App\Support\Platform\Approvals\ApprovalEvents::REFUSED)->count();

        $this->forgetIdentity();
        foreach ([$his, $done] as $ap) $this->assertStringNotContainsString('/stepup', (string) $this->actingAs($boss)->from('/')->post(route('approvals.approve', $ap->id))->headers->get('Location'));
        $this->actingAs($boss)->from('/')->post(route('approvals.approve', $open->id))->assertRedirectContains('/stepup');

        $this->flushSession();
        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($boss, 'inst-stepup-000002')['access_token']);
        $say = fn ($ap) => $this->withHeaders($h)->postJson("/api/mobile/v1/approvals/{$ap->id}/approve");
        $say($his)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $say($done)->assertStatus(422)->assertJsonPath('details.reason', 'already_decided');
        $say($open)->assertStatus(428);
        // والردُّ يُكتب في سيرة الطلب كما كان، والسؤالُ عن الهوية ليس ردّاً
        $this->assertSame([2, 2, 0], [$refused($his->id), $refused($done->id), $refused($open->id)]);
        $this->assertSame(['معلّق', 'معلّق'], [$his->refresh()->status, $open->refresh()->status]);
        $this->withHeaders($h)->postJson('/api/mobile/v1/approvals/' . \Illuminate\Support\Str::uuid() . '/approve')->assertNotFound();
    }

    /** ومن يعتمد في وحدةٍ بعينها بمفتاحها لا بالراية الجامعة يُسأل كغيره: كان يعتمد بلا تأكيد */
    public function test_a_narrow_approver_is_asked_too(): void
    {
        $this->hubSetting('approval.stepup', '1');
        $narrow = $this->approver('narrow@test.local', ['flags' => [], 'matrix' => ['tasks' => ['v' => 1, 'e' => 1, 'approve' => 1], 'projects' => ['v' => 1]]]);
        $a = $this->protectedEdit($this->employee, $this->aTask(), ['title' => 'بعد الاعتماد']);
        $this->forgetIdentity();
        $this->actingAs($narrow)->from('/')->post(route('approvals.approve', $a->id))->assertRedirectContains('/stepup');
        $this->assertSame('معلّق', $a->refresh()->status);
        $this->identityConfirmed()->actingAs($narrow)->post(route('approvals.approve', $a->id))->assertRedirect();
        $this->assertSame('معتمد', $a->refresh()->status);
    }
}
