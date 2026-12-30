<?php

namespace Tests\Feature\Reports;

use App\Support\Ai\Ask\AskFigures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\FindReportTool;
use App\Support\Ai\Ask\Tools\RunReportTool;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\ReportRun;
use App\Support\Sources\MirrorScope;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** «أيُّ تقريرٍ يجيبني؟» و«شغّل تقريرَ الأعمار»: الأرقامُ نفسُها ورابطُها، والحقُّ يُفحص ثانيةً */
class AskReportsTest extends AskReadyCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        $this->booksOn(throughUtc: '2026-06-15 06:00:00');
        foreach ([[12, '1200', 'العملاء', 'asset_receivable'], [40, '4000', 'مبيعات', 'income']] as $a) $this->account(...$a);
        $this->partner(7, 'شركة النور');
        $this->entry('2026-05-02', [[12, '1500.125', '0', ['due_day' => '2026-05-12', 'partner_odoo_id' => 7]], [40, '0', '1500.125']]);
    }

    public function test_it_names_the_report_and_its_link_comes_from_the_tool(): void
    {
        $r = AskTools::run('hub_find_report', ['about' => 'من لم يسدد لنا'], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame('أعمار ما لنا', $r['rows'][0]['report']);
        $said = ['kind' => 'answer', 'answer' => 'تقرير «أعمار ما لنا» يجيبك [#1].', 'sources' => [1]];
        $a = AskPipeline::ask('أي تقرير يجيبني عمن لم يسدد لنا؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_find_report', 'args' => ['about' => 'من لم يسدد لنا']], $said, $said]));
        $this->assertTrue($a['ok']);
        $links = array_column(AskFigures::shape($this->asker, $a['sources']), 'url', 'title');
        $this->actingAs($this->asker)->get($links['أعمار ما لنا'])->assertOk()->assertSee('1,500.125');
        $this->actingAs($this->asker);
        $this->assertStringContainsString('أعمار ما لنا', view('ask._figures', ['sets' => AskFigures::shape($this->asker, $a['sources'])])->render());
    }

    public function test_it_runs_the_report_with_the_figures_of_its_screen(): void
    {
        $r = AskTools::run('hub_run_report', ['report' => 'receivable'], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(ReportRun::open($this->asker, 'receivable', [])->answer()['headline']['value'], $r['measured'][0]['value']);
        $this->assertSame('1500.125', $r['measured'][0]['value']);
        $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->assertSee('1,500.125')->assertSee('شركة النور');
        $good = 'لنا 1,500.125 د.ك بحسب تقرير الأعمار [#1].';
        $script = fn (string $x) => new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_run_report', 'args' => ['report' => 'receivable']], ['kind' => 'answer', 'answer' => $x, 'sources' => [1]], ['kind' => 'answer', 'answer' => $x, 'sources' => [1]]]);
        $this->assertSame($good, AskPipeline::ask('شغّل تقرير الأعمار', $this->asker, $script($good))['answer']);
        $this->assertStringNotContainsString('7,777', (string) AskPipeline::ask('شغّل تقرير الأعمار', $this->asker, $script($good . "\nوسنحصّل 7,777 د.ك."))['answer']);
    }

    public function test_a_report_that_does_not_open_is_not_named_and_a_saved_answer_does_not_outlive_the_right(): void
    {
        $find = new FindReportTool();
        $run = new RunReportTool();
        $seen = [$find->run($this->asker, ['about' => 'ذمم'])->seen, $run->run($this->asker, ['report' => 'receivable'])->seen];
        $this->assertSame([true, true], [$find->stillVisible($this->asker, $seen[0]), $run->stillVisible($this->asker, $seen[1])]);

        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $this->co->id, false, 'إيقاف');
        $u = $this->asker->fresh('role');
        $this->assertSame([false, false], [$find->stillVisible($u, $seen[0]), $run->stillVisible($u, $seen[1])]);
        $offered = json_encode(AskToolRegistry::current()->offered($u, AskTools::catalog($u)), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('قائمة الدخل', $offered);
        $this->assertFalse(AskTools::run('hub_run_report', ['report' => 'profit'], $u)['ok']);
        $this->assertStringNotContainsString('أعمار ما لنا', (string) json_encode(AskTools::run('hub_find_report', ['about' => 'ذمم'], $u), JSON_UNESCAPED_UNICODE));
    }
}
