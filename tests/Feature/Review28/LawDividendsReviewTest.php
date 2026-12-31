<?php

namespace Tests\Feature\Review28;

use App\Models\GovernanceAct;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Dividends;
use App\Support\Law\Facts\FactBook;
use Tests\Feature\Law\LawFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ لحساب الأرباح حين تُكتب الحصصُ الصحيحة بعد الدفع */
class LawDividendsReviewTest extends TestCase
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
        $this->act = $this->minutes(['kind' => GovernanceAct::DIVIDEND, 'amount' => '1000.000', 'currency' => 'د.ك']);
        $this->clerk = $this->secretary();
    }

    private function owns(string $name, string $share, string $from = '2024-01-01'): LegalEntityFact
    {
        return $this->fact($this->entity, 'shareholder', ['name' => $name, 'percentage' => $share], $from);
    }

    private function pay(string $holding, string $amount)
    {
        return $this->actingAs($this->clerk)->from('/')->post(route('law.minute', $this->act->id), ['do' => 'pay', 'owner' => $holding, 'amount' => $amount, 'paid_on' => '2027-03-05', 'reference' => 'TR-' . $amount]);
    }

    /** @param array{from: string} $said */
    private function rewrite(LegalEntityFact $f, string $share, array $said, bool $correction): LegalEntityFact
    {
        $this->actingAs($by = $this->person(self::WRITE));

        return FactBook::record($by, $this->entity, 'shareholder', ['name' => $f->said()['name'], 'percentage' => $share], $said, (string) $f->id, $correction, $correction ? 'خطأٌ في النقل من العقد' : null);
    }

    // نقلُ حصةٍ وقع قبل القرار وكُتب بعد الدفع: يُنسى ما قبضه المالك، فيُكتب له نصيبُه مرّةً ثانية
    public function test_what_an_owner_received_follows_their_holding_when_a_past_change_is_written_later(): void
    {
        $salem = $this->owns('سالم الراشد', '50');
        $this->owns('هدى الراشد', '50');
        $this->approved($this->act);
        $this->pay((string) $salem->id, '500')->assertSessionHasNoErrors();
        $now = $this->rewrite($salem, '40', ['from' => '2027-02-01'], false);
        $this->owns('بدر الراشد', '10', '2027-02-01');
        $his = array_column(Dividends::of($this->clerk, $this->act->fresh())['owners'], null, 'name')['سالم الراشد'];
        $this->assertSame('400.000', $his['due']);
        $this->pay((string) $now->id, '400')->assertSessionHasErrors('amount');
    }

    // قبض المالكُ 600 ونصيبُه بعد التصحيح 200: تقول الصفحةُ «دُفعت كلُّها» ولا تقول إن 400 زادت عن حقّه
    public function test_what_was_paid_over_a_corrected_part_is_said(): void
    {
        $salem = $this->owns('سالم الراشد', '60');
        $huda = $this->owns('هدى الراشد', '40');
        $this->approved($this->act);
        $this->pay((string) $salem->id, '600')->assertSessionHasNoErrors();
        $this->rewrite($salem, '20', ['from' => '2024-01-01'], true);
        $this->rewrite($huda, '80', ['from' => '2024-01-01'], true);
        $html = $this->actingAs($this->clerk)->get(route('m.show', ['acts', $this->act->id]))->assertOk()->getContent();
        preg_match('#<b>(?:<bdi>)?سالم الراشد(?:</bdi>)?</b><small>يملك.*?</li>#us', (string) $html, $m);
        $this->assertStringContainsString('200.000', $m[0]);
        $this->assertStringNotContainsString('وكُتب أنها دُفعت كلُّها', $m[0]);
        $this->assertStringContainsString('400.000', $m[0]);
    }
}
