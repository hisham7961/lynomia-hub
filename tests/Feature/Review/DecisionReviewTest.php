<?php

namespace Tests\Feature\Review;

use App\Models\Decision;
use App\Models\EvidenceLink;
use App\Models\Project;
use App\Support\Insights\Decisions\DecisionCase;
use Tests\TestCase;

class DecisionReviewTest extends TestCase
{
    private Decision $d;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-10 09:00:00');
        $this->seedCore();
        $this->d = Decision::create(['title' => 'افتتاح فرع', 'reason' => 'الطلب يزيد', 'exec_id' => $this->employee->id, 'owner_id' => $this->owner->id]);
        $this->actingAs($this->owner)->identityConfirmed();
    }

    private function do(array $in)
    {
        return $this->post(route('decisions.case', $this->d->id), $in);
    }

    /** @return array{0: string, 1: Project} */
    private function agreed(): array
    {
        $this->do(['do' => 'option', 'name' => 'فرع', 'gain' => '900', 'worst' => '10', 'cash_need' => '100', 'law' => 'clear',
            'goals' => 'serves', 'ability' => 'enough', 'reaction' => 'none', 'risk' => 'x', 'risk_likelihood' => 'low', 'risk_effect' => 'low'])->assertSessionHasNoErrors();
        $o = DecisionCase::current($this->d->id)->options->last()->id;
        $p = Project::create(['name' => 'دراسة', 'budget' => 1500, 'status' => 'قيد التنفيذ']);
        $this->do(['do' => 'evidence', 'option' => $o, 'role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $p->id])])->assertSessionHasNoErrors();
        $this->do(['do' => 'plan', 'cash_available' => '1000', 'measure' => 'م', 'measure_unit' => 'د.ك', 'expected_value' => '200', 'review_on' => '2026-08-01'])->assertSessionHasNoErrors();
        $this->do(['do' => 'choose', 'option' => $o, 'why' => 'w'])->assertSessionHasNoErrors();
        $this->do(['do' => 'agree'])->assertSessionHasNoErrors();

        return [$o, $p];
    }

    /** What the agreed round says about itself (confidence, reasons) must be what was agreed on. */
    public function test_the_agreed_weighing_does_not_change_when_evidence_is_withdrawn_later(): void
    {
        $this->agreed();
        $was = DecisionCase::page($this->owner, $this->d->fresh())['weighing'];
        $this->do(['do' => 'withdraw', 'evidence' => EvidenceLink::sole()->id]);
        $now = DecisionCase::page($this->owner, $this->d->fresh())['weighing'];
        $this->assertSame([$was['sure'], $was['because']], [$now['sure'], $now['because']]);
    }

    public function test_the_agreed_weighing_does_not_change_when_the_source_record_is_deleted_later(): void
    {
        [, $p] = $this->agreed();
        $this->travelTo('2026-09-10 09:00:00');
        $was = DecisionCase::page($this->owner, $this->d->fresh())['weighing'];
        $p->delete();
        $now = DecisionCase::page($this->owner, $this->d->fresh())['weighing'];
        $this->assertSame([$was['sure'], $was['because']], [$now['sure'], $now['because']]);
    }

    /** Fresh evidence attached twice to a copied option is one row. */
    public function test_the_same_evidence_after_reopening_is_one_row(): void
    {
        [, $p] = $this->agreed();
        $this->do(['do' => 'reopen', 'why' => 'y'])->assertSessionHasNoErrors();
        $o = DecisionCase::current($this->d->id)->options->last()->id;
        $this->do(['do' => 'evidence', 'option' => $o, 'role' => 'supports', 'kind' => 'record', 'link' => route('m.show', ['projects', $p->id])])->assertSessionHasNoErrors();
        $this->assertSame(1, EvidenceLink::where('option_id', $o)->count());
    }

    /** Editing only the bad case through a partial request skips the "worst <= gain" rule. */
    public function test_worst_cannot_exceed_the_stored_gain(): void
    {
        $this->do(['do' => 'option', 'name' => 'فرع', 'gain' => '100', 'worst' => '10'])->assertSessionHasNoErrors();
        $o = DecisionCase::current($this->d->id)->options->last();
        $this->do(['do' => 'option', 'option' => $o->id, 'name' => 'فرع', 'worst' => '500']);
        $this->assertSame('10.000', $o->fresh()->worst);
    }
}
