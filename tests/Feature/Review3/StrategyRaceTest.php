<?php

namespace Tests\Feature\Review3;

use App\Models\Idea;
use App\Models\Strategy\OpportunityPaper;
use App\Models\Strategy\Plan;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\PlanDesk;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Strategy\StrategyFixture;
use Tests\TestCase;

/**
 * تزامنٌ حقيقيّ باتصالين على MySQL: الثاني يُتمّ عملَه في اللحظة التي يوشك فيها الأولُ أن يقفل.
 * لقطةُ القراءة (REPEATABLE READ) أُخذت قبل القفل، فما يُقرأ بعده بلا قفلٍ قديم.
 */
class StrategyRaceTest extends TestCase
{
    use StrategyFixture;

    /** @var list<string> بلا معاملةٍ حول الاختبار: الاتصالُ الثاني لا يرى ما لم يُثبَّت */
    protected $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('التزامنُ يُقاس على MySQL وحدَه');
        $this->bootStrategy();
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;   // ما ثُبِّت هنا يُمحى بهجرةٍ جديدة للاختبار التالي
        parent::tearDown();
    }

    /** ما يفعله الآخرُ باتصاله، مرةً واحدة، حين يوشك هذا الاتصالُ أن ينفّذ ما يطابق `$when` */
    private function meanwhile(string $when, callable $other): void
    {
        $mine = DB::getDefaultConnection();
        config(['database.connections.second' => config("database.connections.{$mine}")]);
        $done = false;
        DB::connection($mine)->beforeExecuting(function (string $sql) use (&$done, $when, $other, $mine) {
            if ($done || ! preg_match($when, $sql)) return;
            $done = true;
            DB::setDefaultConnection('second');
            try {
                $other();
            } finally {
                DB::setDefaultConnection($mine);
            }
        });
    }

    public function test_اعتمادان_معاً_لخطتين_في_المدة_نفسها(): void
    {
        [$a, $b] = [$this->drafted(), $this->drafted()];
        foreach ([$a, $b] as $p) PlanDesk::submit($this->writer, $p);
        $this->meanwhile('/from `companies`.*for update/', fn () => PlanDesk::decide($this->approver, $a, true, null));
        try {
            PlanDesk::decide($this->approver, $b, true, null);
        } catch (ValidationException) {
        }
        $this->assertSame(1, Plan::query()->where('state', 'in_force')->count(), 'للشركة خطتان نافذتان في المدة نفسها');
    }

    public function test_فرصةٌ_تصير_مبادرةً_والخطةُ_تُعتمد_في_اللحظة_نفسها(): void
    {
        $p = $this->drafted();
        $i = Idea::create(['title' => 'توصيل مبرد', 'impact' => 5, 'confidence' => 5, 'ease' => 5]);
        ChanceDesk::write($this->writer, (string) $i->id, (string) $this->co->id, ['gain_low' => '10', 'cost_high' => '5', 'currency' => 'KWD', 'figures_from' => 'x', 'serves' => 'none', 'risk' => 'x', 'risk_likelihood' => 'low', 'risk_effect' => 'low', 'known' => 'x']);
        Evidence::attach($this->writer, 'ideas', $i, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'x'], (string) $this->co->id);
        $this->meanwhile('/from `strategic_plans`.*for update/', function () use ($p) {
            PlanDesk::submit($this->writer, $p);
            PlanDesk::decide($this->approver, $p, true, null);
        });
        try {
            ChanceDesk::toInitiative($this->writer, (string) $i->id, (string) $p->id);
        } catch (ValidationException) {
        }
        $this->assertSame(1, PlanDesk::inForce($p)->initiatives()->count(), 'دخلت مبادرةٌ في النسخة بعد اعتمادها');
        $this->assertSame(1, OpportunityPaper::query()->count());
    }

    public function test_ترقيتان_معاً_سجلٌّ_واحد(): void
    {
        $p = $this->approved();
        $key = $this->initiativeKey($p);
        PlanDesk::ask($this->writer, $p, $key);
        $this->meanwhile('/from `strategic_plans`.*for update/', fn () => PlanDesk::answer($this->approver, $p, $key, true));
        try {
            PlanDesk::answer($this->approver, $p, $key, true);
        } catch (ValidationException) {
        }
        $this->assertSame(1, \App\Models\Project::query()->count());
    }
}
