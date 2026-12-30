<?php

namespace Tests\Feature\Strategy;

use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;

/** «أين نحن من الخطة؟» و«ما الذي تأخر؟»: جوابُ المساعد جوابُ الشاشة، والمختلَقُ لا يُنشر، والحقُّ يُفحص ثانيةً */
class StrategyAskTest extends AskReadyCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-07-02 09:00');
        $this->co = $this->alpha;
        $this->on($this->co);
        $all = array_fill_keys(['okrs', 'krs', 'projects', 'decisions'], ['v' => 1, 'a' => 1, 'e' => 1]);
        $this->writer = $this->reader([$this->co->id], $all);
        $this->approver = $this->reader([$this->co->id], $all, ['flags' => ['approve' => 1]]);
        $this->goal = $this->objective('الوصول إلى مئة عميل');
        $this->kr = $this->kr($this->goal, 'عدد العملاء', '0', '100', '20');
    }

    public function test_حسابُ_الشاشة_وسببُ_المراجعة(): void
    {
        $p = $this->approved();
        $key = self::line(PlanPage::now($this->writer, $p)['lines'], 'goal')['key'];
        PlanReviewing::take($this->writer, $p, [$key => 'تأخر الترخيص'], null, null);
        $r = AskTools::run('hub_plan_standing', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([['الوصول إلى مئة عميل', 'متأخر', 20, 50, 'كُتب باليد', 'تأخر الترخيص'], ['فتح فرع الجهراء', 'لا نعرف', null, null, null, null]],
            array_map(fn ($x) => [$x['what'], $x['state'], $x['progress'], $x['expected_today'], $x['source'], $x['reason_given']], $r['rows']));
        $late = AskTools::run('hub_plan_late', [], $this->asker);
        $this->assertSame(['الوصول إلى مئة عميل'], array_column($late['rows'], 'what'));
    }

    public function test_المختلَقُ_لا_يُنشر(): void
    {
        $this->approved();
        $ask = fn (string $said) => AskPipeline::ask('أين نحن من الخطة؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_plan_standing', 'args' => []], ['kind' => 'answer', 'answer' => $said, 'sources' => [1]], ['kind' => 'answer', 'answer' => $said, 'sources' => [1]]]));
        $this->assertStringContainsString('20%', (string) $ask('هدف مئة عميل عند 20% والمنتظر 50%.')['answer']);
        $this->assertStringNotContainsString('83', (string) ($ask('الخطة كلها عند 83%.')['answer'] ?? ''));
    }

    public function test_لا_تُعرض_لمن_لا_يقرأ_ولا_يبقى_جوابُها_بعد_المنع(): void
    {
        $this->approved();
        $offered = fn ($u) => array_keys(AskToolRegistry::current()->offered($u, AskTools::catalog($u)));
        $this->assertContains('hub_plan_standing', $offered($this->asker));
        $this->assertNotContains('hub_plan_standing', $offered($this->scopedUser('b@ask.local', [$this->beta->id])));
        $this->assertNotContains('hub_plan_late', $offered($this->scopedUser('c@ask.local', [$this->alpha->id], ['projects'])));
        $seen = AskTools::run('hub_plan_standing', [], $this->asker)['seen'] ?? ['companies' => [(string) $this->co->id]];
        $tool = app(\App\Support\Ai\Ask\Tools\PlanStandingTool::class);
        $this->assertTrue($tool->stillVisible($this->asker, $seen));
        // ما قيل من المبيعات والمشاريع يسقط بسقوط بابه، ولو بقيت الأهداف
        $okrs = $this->scopedUser('d@ask.local', [$this->alpha->id], ['okrs']);
        $this->assertTrue($tool->stillVisible($okrs, $seen));
        $this->assertFalse($tool->stillVisible($okrs, ['areas' => ['sales']] + $seen));
        $this->assertFalse($tool->stillVisible($okrs, ['projects' => true] + $seen));
        $this->on($this->co, false);
        $this->assertFalse($tool->stillVisible($this->asker, $seen));
        $this->assertNotContains('hub_plan_standing', $offered($this->asker));
        $this->assertFalse(AskTools::run('hub_plan_standing', [], $this->asker)['ok']);
    }
}
