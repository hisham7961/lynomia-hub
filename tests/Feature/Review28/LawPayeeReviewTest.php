<?php

namespace Tests\Feature\Review28;

use App\Models\GovernanceAct;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Dividends;
use App\Support\Law\Facts\FactBook;
use Tests\Feature\Law\LawFixture;
use Tests\TestCase;

/** مراجعةُ تتبُّع الدفعة لصاحبها */
class LawPayeeReviewTest extends TestCase
{
    use LawFixture;

    private LegalEntity $entity;

    private GovernanceAct $act;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->linked($this->entity = $this->entity(), $this->co);
        $this->clerk = $this->secretary();
        $this->act = $this->approved($this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']));
    }

    /** @param array<string, string> $more */
    private function owns(string $name, string $share, array $more = []): LegalEntityFact
    {
        return $this->fact($this->entity, 'shareholder', ['name' => $name, 'percentage' => $share] + $more);
    }

    /** @param array<string, string> $more */
    private function rewrite(LegalEntityFact $f, string $name, string $share, string $from, array $more = [], bool $correction = false): LegalEntityFact
    {
        return FactBook::record($this->owner, $this->entity, 'shareholder', ['name' => $name, 'percentage' => $share] + $more, ['from' => $from], (string) $f->id, $correction, 'كما في السجل التجاريّ');
    }

    private function pay(LegalEntityFact $to, string $amount)
    {
        return $this->actingAs($this->clerk)->from('/')->post(route('law.minute', $this->act->id), ['do' => 'pay', 'owner' => $to->id, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount]);
    }

    private function tell(string $to)
    {
        return $this->confirmed($this->clerk)->from('/')->post(route('law.minute', $this->act->id), ['do' => 'whose', 'line' => LegalDividendPayment::query()->sole()->id, 'to' => $to, 'reason' => 'صورةُ التحويل باسمه']);
    }

    /** @return array{0: array<string, ?string>, 1: int} ما دُفع لكلِّ مالك، وما لا يُعرف صاحبُه */
    private function now(): array
    {
        $d = Dividends::of($this->clerk, $this->act->fresh());

        return [array_column($d['owners'], 'paid', 'id'), $d['stray']];
    }

    // باع سالم حصّتَه لبدر ثم سُحبت حصّةُ سالم: تنتقل دفعةُ سالم إلى بدر بصمت، فلا يُدفع لبدر نصيبُه
    public function test_withdrawing_a_sold_holding_does_not_hand_its_payment_to_the_buyer(): void
    {
        $salem = $this->owns('سالم', '100');
        $this->pay($salem, '1000')->assertSessionHasNoErrors();
        $badr = $this->rewrite($salem, 'بدر', '100', '2026-06-01');
        $this->assertSame([[(string) $badr->id => '0'], 1], $this->now());
        FactBook::withdraw($this->owner, $this->entity, (string) $salem->id, 'لم يكن مالكاً قطّ');
        $this->assertSame([[(string) $badr->id => '0'], 1], $this->now());
    }

    // دُفعت لصاحب الرقم ١١١، ثم كُتبت الحصّةُ لسميّه بلا رقمٍ ثم بتغييرٍ بعده برقمه ٢٢٢: تُنسب إليه دفعةُ غيره، ورقماهما مختلفان
    public function test_a_payment_does_not_reach_an_owner_whose_number_differs_from_the_paid_one(): void
    {
        $one = $this->owns('محمد العلي', '100', ['identifier' => '111']);
        $this->pay($one, '1000')->assertSessionHasNoErrors();
        $other = $this->rewrite($one, 'محمد العلي', '100', '2026-06-01');
        $other = $this->rewrite($other, 'محمد العلي', '100', '2026-07-01', ['identifier' => '222']);
        $this->assertSame([[(string) $other->id => '0'], 1], $this->now());
    }

    // باعها لسميّه بلا رقم، فتبعت الدفعةُ المشتري: لا يقدر أحدٌ أن يقول إنها ليست له، وإن أُزيلت لم تُكتب للبائع. فلا يُدفع للمشتري أبداً إلا بمحو ما دُفع
    public function test_a_payment_followed_by_name_alone_can_be_said_to_be_someone_elses(): void
    {
        $seller = $this->owns('محمد العلي', '100');
        $this->pay($seller, '1000')->assertSessionHasNoErrors();
        $buyer = $this->rewrite($seller, 'محمد العلي', '100', '2026-06-01', ['identifier' => '222']);
        $this->tell(Dividends::NONE)->assertSessionHasNoErrors();
        $this->pay($buyer, '1000')->assertSessionHasNoErrors();
    }

    // قال شخصٌ إنها لهدى، ثم ظهر في الملفّ صاحبُ الرقم الذي دُفعت له: تبقى على هدى، فيُدفع لسالم مرّتين وتُحرم هدى
    public function test_what_a_person_said_does_not_stand_over_the_number_that_was_paid(): void
    {
        $salem = $this->owns('سالم', '50', ['identifier' => '111']);
        $rest = $this->owns('بدر', '50', ['identifier' => '333']);
        $this->pay($salem, '500')->assertSessionHasNoErrors();
        $huda = $this->rewrite($salem, 'هدى', '50', '2026-06-01', ['identifier' => '222']);
        $this->tell((string) $huda->id)->assertSessionHasNoErrors();
        // وصُحّح الملفّ: نصفُ بدر كان لسالم
        $back = $this->rewrite($rest, 'سالم', '50', '2024-02-01', ['identifier' => '111'], true);
        $this->assertSame('500.000', $this->now()[0][(string) $back->id]);
        $this->pay($back, '499')->assertSessionHasErrors('amount');
    }

    // كُتب رقما مالكين كلٌّ على الآخر ثم صُحّحا: تنتقل دفعةُ سالم إلى هدى على أنها مؤكّدة، فيُدفع له مرّتين ولا يقدر أحدٌ أن يقول لمن هي
    public function test_two_numbers_written_on_each_other_and_corrected_do_not_move_a_payment(): void
    {
        $salem = $this->owns('سالم', '50', ['identifier' => '111']);
        $huda = $this->owns('هدى', '50', ['identifier' => '222']);
        $this->pay($salem, '500')->assertSessionHasNoErrors();
        $this->rewrite($salem, 'سالم', '50', '2024-01-01', ['identifier' => '222'], true);
        $her = $this->rewrite($huda, 'هدى', '50', '2024-01-01', ['identifier' => '111'], true);
        $this->assertSame('0', $this->now()[0][(string) $her->id]);
    }

    // قيل إنها لمحمد، ثم بيعت حصّتُه لسميّه: تتبع المشتري بلا تنبيه، وكأن الشخصَ قالها عنه
    public function test_what_was_said_of_a_holding_later_sold_to_a_namesake_is_marked_as_unproven(): void
    {
        $was = $this->owns('سالم', '100');
        $this->pay($was, '500')->assertSessionHasNoErrors();
        $said = $this->rewrite($was, 'محمد العلي', '100', '2026-06-01');
        $this->tell((string) $said->id)->assertSessionHasNoErrors();
        $this->rewrite($said, 'محمد العلي', '100', '2026-07-01', ['identifier' => '222']);
        $l = Dividends::of($this->clerk, $this->act->fresh())['lines'][0];
        $this->assertTrue($l['weak'] || $l['loose']);
    }

    // الهاتفُ لا يفرّق بين دفعةٍ مؤكّدةٍ وأخرى لم تتبع إلا الاسم: لا يعرف من يقرؤه أن عليه أن يقول لمن هي
    public function test_the_phone_tells_a_payment_followed_by_name_alone_from_a_certain_one(): void
    {
        $read = function (): array {
            app('auth')->forgetGuards();
            $l = $this->phone($this->clerk)->getJson('/api/mobile/v1/ops/law/acts/' . $this->act->id)->assertOk()->json('data.dividend.payments.0');
            app('auth')->forgetGuards();
            $this->flushHeaders();

            return array_diff_key($l, ['id' => 1, 'owner_id' => 1]);
        };
        $was = $this->owns('محمد العلي', '100');
        $this->pay($was, '500')->assertSessionHasNoErrors();
        $sure = $read();
        $this->rewrite($was, 'محمد العلي', '100', '2026-06-01');
        $this->assertTrue(Dividends::of($this->clerk, $this->act->fresh())['lines'][0]['weak']);
        $this->assertNotEquals($sure, $read());
    }
}
