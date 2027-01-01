<?php

namespace Tests\Feature\AiHub;

use App\Models\Idea;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Strategy\ChanceDesk;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\Strategy\AsksOfSections;
use Tests\Feature\Strategy\StrategyFixture;

class OpportunitiesLeakTest extends AskReadyCase
{
    use AsksOfSections, StrategyFixture {
        AsksOfSections::seedCore insteadof StrategyFixture;
    }

    private const PAPER = ['gain_low' => '468135', 'cost_high' => '200000', 'currency' => 'KWD', 'figures_from' => 'عرض المورد بمبلغ 197500 دينار', 'risk' => 'تأخر الترخيص', 'risk_likelihood' => 'medium', 'risk_effect' => 'medium', 'known' => 'ك', 'unknown' => 'ل', 'find_out' => null, 'serves' => 'none', 'objective_id' => null, 'months' => null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    public function test_figures_source_is_hidden_with_the_figures(): void
    {
        $i = Idea::create(['title' => 'فكرة', 'impact' => 8, 'confidence' => 6, 'ease' => 5, 'status' => 'معتمدة']);
        ChanceDesk::write($this->writer, (string) $i->id, (string) $this->co->id, self::PAPER);
        $u = $this->asks(['okrs', 'ideas', 'projects']);
        $this->actingAs($u)->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertDontSee('197500');   // الصفحةُ تحجبه
        $this->assertStringNotContainsString('197500', self::raw($this->reads('hub_opportunities', $u)));
    }

    public function test_idea_of_another_companys_project_is_not_told_as_this_companys(): void
    {
        $far = $this->company('شركة باء');
        $this->on($far);
        $p = $this->project('مشروع باء', [], $far);
        Idea::create(['title' => 'فكرةُ باء وحدها', 'impact' => 8, 'status' => 'معتمدة', 'project_id' => $p->id]);
        $u = $this->asks(['okrs', 'ideas', 'projects'], [$this->co->id, $far->id]);
        $r = $this->reads('hub_opportunities', $u, ['company' => 'شركة ألف']);
        $this->assertSame([], array_column($r['rows'], 'opportunity'), (string) $r['note']);
    }
}
