<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Reconcile\After;
use App\Support\Fabric\Reconcile\ByHand;
use App\Support\Fabric\Reconcile\CaseDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * ما يقبله شخصٌ كما هو: بسببه، وعلى ما قرأه، ويُعرف من هو، ولا يُغيَّر به ما قالته المصادر.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Reconcile/APersonDecidesTest.php (بلا موافقةِ ثانٍ ولا حدود)
 */
class WhatAPersonAcceptsTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, RefreshDatabase, ThingsOfTheWorld;

    private ConnectSource $gate;

    private ConnectSource $bank;

    private ByHand $byHand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $this->allWasRead();
        $this->byHand = $this->app->make(ByHand::class);
        $this->actingAs($this->owner);
    }

    private function aPayoutThatIsShort(string $came = '291'): ReconciliationCase
    {
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'PAY2026', 'expected_on' => '2026-05-18']);
        $this->moves($this->bank, 'm-1', '2026-05-18', $came, ['reference' => 'PAY2026']);
        $this->reconciled('2026-05-14', '2026-05-14');

        return $this->caseOf('payout_bank', 'po-1');
    }

    private function accept(ReconciliationCase $case, string $why = 'أبقى البنكُ رسمَه', ?User $by = null, ?string $seen = null, ?string $company = null): ReconciliationCase
    {
        return $this->byHand->accept($by ?? $this->owner, $company ?? (string) $this->ours->id, $case->id, $why, $seen ?? ByHand::seen($case));
    }

    public function test_a_difference_is_let_stand_with_a_reason_and_opens_again_when_the_amounts_move(): void
    {
        $case = $this->aPayoutThatIsShort();
        $this->assertSame(['payout_bank po-1 | 294 - 291 | open: discrepancy'], $this->cases());
        $facts = DB::table('fabric_records')->count();
        $done = $this->accept($case);
        $this->assertSame(['accepted', (string) $this->owner->id, 'أبقى البنكُ رسمَه', $case->lock_version + 1], [$done->state, $done->accepted_by, $done->why, $done->lock_version]);
        $audit = DB::table('audits')->where('action', ByHand::AUDIT[ReconciliationCase::ACCEPTED])->first();
        $after = json_decode((string) $audit->after, true);
        $this->assertSame([(string) $this->owner->id, (string) $this->ours->id, $case->id, 'أبقى البنكُ رسمَه', '3.000000'], [(string) $audit->user_id, $audit->record_id, $after['case'], $after['why'], self::amount($after['difference'])]);
        $this->assertSame(['opened', 'accepted'], $this->steps($case));

        // الطرفان كما قالهما مصدراهما، والمطابقةُ لا تفتحه ما بقيت المبالغ
        $this->assertSame($facts, DB::table('fabric_records')->count());
        $this->reconciled('2026-05-01', '2026-05-25');
        $this->assertSame(['payout_bank po-1 | 294 - 291 | accepted: discrepancy'], $this->cases());
        // ولا حين يتغيّر ما يُقال عنها والمبالغُ هي هي: لم يُقرأ البنكُ بعدُ إلى موعده
        $this->allWasRead('2026-05-16 09:00:00', 'movements');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame([['payout_bank po-1 | 294 - 291 | accepted: discrepancy'], ['opened', 'accepted']], [$this->cases(), $this->steps($case)]);
        $this->allWasRead();

        $this->moves($this->bank, 'm-1', '2026-05-18', '290', ['reference' => 'PAY2026'], '2026-05-24T08:00:00Z');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['payout_bank po-1 | 294 - 290 | reopened: discrepancy'], $this->cases());
        $this->assertSame([null, null, null], [$case->fresh()->accepted_by, $case->fresh()->why, $case->fresh()->closed_at]);
        $this->assertSame(['opened', 'accepted', 'reopened'], $this->steps($case));
    }

    /** ما قُبل ثم اتّفق طرفاه سُوّي، وما رُجع عن قبوله يبقى مفتوحاً */
    public function test_an_accepted_case_can_be_opened_again_by_a_person_and_settles_when_both_agree(): void
    {
        $case = $this->aPayoutThatIsShort();
        $this->assertRefused('not_accepted', fn () => $this->byHand->reopen($this->owner, (string) $this->ours->id, $case->id, 'سبب', ByHand::seen($case)));
        $case = $this->accept($case);
        $this->assertRefused('closed_already', fn () => $this->accept($case));
        $this->assertRefused('without_a_reason', fn () => $this->byHand->reopen($this->owner, (string) $this->ours->id, $case->id, ' ', ByHand::seen($case)));
        $case = $this->byHand->reopen($this->owner, (string) $this->ours->id, $case->id, 'راجعنا البنك', ByHand::seen($case));
        $this->assertSame(['reopened', null, null], [$case->state, $case->accepted_by, $case->closed_at]);
        $this->assertSame(1, DB::table('audits')->where('action', ByHand::AUDIT[ReconciliationCase::REOPENED])->count());
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['opened', 'accepted', 'reopened'], $this->steps($case), 'المطابقةُ لا تعيد قولَه');
        $this->assertSame((string) $this->owner->id, DB::table('reconciliation_steps')->orderByDesc('id')->value('made_by'));

        $this->accept($case);
        $this->moves($this->bank, 'm-1', '2026-05-18', '294', ['reference' => 'PAY2026'], '2026-05-24T08:00:00Z');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame([['payout_bank po-1 | 294 - 294 | settled: agreed'], null], [$this->cases(), $case->fresh()->accepted_by]);
    }

    /** يعتمد الشخصُ ما رآه: مبلغٌ تحرّك، أو دليلٌ تغيّر والمبلغُ هو هو */
    public function test_a_yes_to_a_case_that_moved_since_is_no_yes(): void
    {
        $case = $this->aPayoutThatIsShort('200');
        $seen = ByHand::seen($case);
        $this->moves($this->bank, 'm-1', '2026-05-18', '100', ['reference' => 'PAY2026'], '2026-05-24T08:00:00Z');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertRefused('changed_meanwhile', fn () => $this->accept($case, seen: $seen));

        $seen = ByHand::seen($case->fresh());
        $this->moves($this->bank, 'm-9', '2026-05-19', '5', ['reference' => 'PAY2026', 'state' => 'pending']);
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame([ReconciliationCase::OPEN, 1], [$this->caseOf('payout_bank', 'po-1')->state, $this->caseOf('payout_bank', 'po-1')->evidence['asked']], 'المبلغُ هو هو، وصار حولَه سؤال');
        $this->assertRefused('changed_meanwhile', fn () => $this->accept($case, seen: $seen));
        $this->assertSame(['open', 0], [$case->fresh()->state, DB::table('audits')->where('action', ByHand::AUDIT[ReconciliationCase::ACCEPTED])->count()]);
    }

    public function test_who_may_not_decide_and_who_does_not_see_both_sides_decide_nothing(): void
    {
        $case = $this->aPayoutThatIsShort();
        $all = ['v' => 1, 'e' => 1];
        $sees = ['v' => 1, 'fieldsec' => 1];
        $reads = $this->reader(['fin', 'banks']);
        $noBank = $this->reader(role: ['matrix' => ['fin' => $all]]);
        $hidden = $this->reader(role: ['matrix' => ['fin' => $all, 'banks' => $sees], 'field_rules' => ['banks' => ['balance' => 'hide']]]);
        $elsewhere = $this->reader(companies: [$this->theirs], role: ['matrix' => ['fin' => $all, 'banks' => $sees]]);
        $decides = $this->reader(companies: [$this->ours], role: ['matrix' => ['fin' => $all, 'banks' => $sees]]);
        $this->assertSame([false, false, true], [CaseDesk::mayDecide($reads, (string) $this->ours->id), CaseDesk::mayDecide($elsewhere, (string) $this->ours->id), CaseDesk::mayDecide($decides, (string) $this->ours->id)]);
        foreach ([['may_not_decide', $reads], ['is_unknown', $noBank], ['is_unknown', $hidden], ['is_unknown', $elsewhere]] as [$why, $by]) $this->assertRefused($why, fn () => $this->accept($case, by: $by));
        // حالةُ غيرنا برقمها، ومن بوّابة شركةٍ أخرى يراها كذلك
        $this->assertRefused('is_unknown', fn () => $this->accept($case, company: (string) $this->theirs->id));
        $this->assertRefused('without_a_reason', fn () => $this->accept($case, ' '));

        // من يحتاج موافقةَ غيره لا يقرّر وحدَه
        \App\Models\Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'fin:e']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertRefused('may_not_decide', fn () => $this->accept($case, by: $decides->fresh()));
        $this->assertSame('open', $case->fresh()->state);
    }

    /** الجوابُ عن سؤال ربطٍ يُرى أثرُه في يومه في الحال */
    public function test_an_answer_about_a_transfer_is_seen_in_its_case_at_once(): void
    {
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'AAA', 'expected_on' => '2026-05-16']);
        $this->moves($this->bank, 'm-1', '2026-05-15', '294', ['reference' => 'BBB']);
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame([['payout_bank po-1 | 294 - none | open: discrepancy'], 1], [$this->cases(), $this->caseOf('payout_bank', 'po-1')->evidence['asked']]);
        $desk = $this->app->make(Desk::class);
        $question = $desk->questions($this->owner, (string) $this->ours->id, 'transfer')['rows'][0];
        $change = $desk->answer($this->owner, (string) $this->ours->id, $question['id'], true, 'كشفُ المزوّد يذكره', $question['seen']);
        $this->app->make(After::class)->deciding((string) $this->ours->id, [$change]);
        $this->assertSame(['payout_bank po-1 | 294 - 294 | settled: agreed'], $this->cases());

        $undone = $desk->undo($this->owner, (string) $this->ours->id, $change->id, 'كان لمزوّدٍ آخر', (int) DB::table('fabric_entities')->where('id', $change->fabric_entity_id)->value('lock_version'));
        $this->app->make(After::class)->deciding((string) $this->ours->id, [$undone]);
        $this->assertSame(['payout_bank po-1 | 294 - none | reopened: discrepancy'], $this->cases());
    }

    /** إعادةُ النظر عونٌ لا شرط: عطلُها لا يُسقط قراراً حُفظ */
    public function test_a_look_that_fails_does_not_undo_the_answer(): void
    {
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'AAA', 'expected_on' => '2026-05-16']);
        $this->moves($this->bank, 'm-1', '2026-05-15', '294', ['reference' => 'BBB']);
        $this->look($this->ours, 'transfer');
        $question = $this->questions($this->ours)->sole();
        $change = $this->things()->link($question, $this->decides($question->fabric_entity_id));
        DB::listen(static function ($query): void {
            if (str_contains($query->sql, 'reconciliation_cases')) throw new \RuntimeException('عطلٌ مصنوع');
        });
        $this->app->make(After::class)->deciding((string) $this->ours->id, [$change]);
        $this->assertNotNull($this->thingOf($this->ours, 'transfer', $this->bank, 'm:m-1'));
    }
}
