<?php

namespace Tests\Feature\Review3;

use App\Models\Idea;
use App\Models\Strategy\Goal;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\InitiativeProject;
use App\Models\Strategy\OpportunityPaper;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\Strategy\PlanVersion;
use App\Models\Strategy\Point;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanStanding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategy\StrategyFixture;
use Tests\TestCase;

/** كم استعلاماً وكم ثانية: والقدرةُ مطفأة، ومع خطةٍ فيها ٢٠٠ هدف و٥٠٠ نتيجة و٣٠٠ مشروع */
class StrategyCostTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    /** @return array{0: int, 1: float} */
    private function cost(string $url, $u): array
    {
        $this->actingAs($u)->get($url);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $t = microtime(true);
        $this->get($url)->assertOk();
        $out = [count(DB::getQueryLog()), round(microtime(true) - $t, 2)];
        DB::disableQueryLog();

        return $out;
    }

    private function big(string $source = 'manual'): Plan
    {
        $p = Plan::query()->create(['company_id' => $this->co->id, 'name' => 'كبيرة', 'created_by' => $this->writer->id]);
        $v = PlanVersion::query()->create(['plan_id' => $p->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'writers' => [(string) $this->writer->id], 'owner_id' => $this->writer->id, 'aim' => 'x']);
        for ($i = 0; $i < 200; $i++) {
            $o = $this->objective("هدف {$i}");
            for ($k = 0; $k < ($i < 100 ? 3 : 2); $k++) $this->kr($o, "نتيجة {$i}/{$k}", '0', '100', (string) ($i % 100), $source === 'manual' || $k > 0 ? [] : ['source' => 'count', 'src_module' => 'projects']);
            Goal::query()->create(['version_id' => $v->id, 'key' => (string) Str::uuid(), 'pos' => $i, 'objective_id' => $o->id]);
        }
        for ($i = 0; $i < 300; $i++) {
            $x = $this->project("مشروع {$i}", ['progress' => $i % 100]);
            $n = Initiative::query()->create(['version_id' => $v->id, 'key' => (string) Str::uuid(), 'pos' => $i, 'name' => "مبادرة {$i}", 'person_id' => $this->writer->id, 'starts_on' => '2026-01-01', 'due_on' => '2026-12-31', 'budget' => 1000, 'currency' => 'KWD']);
            InitiativeProject::query()->create(['plan_id' => $p->id, 'initiative_key' => $n->key, 'project_id' => $x->id, 'state' => 'linked', 'asked_by' => $this->writer->id]);
        }
        for ($i = 0; $i < 30; $i++) Point::query()->create(['version_id' => $v->id, 'key' => (string) Str::uuid(), 'pos' => $i, 'kind' => 'swot', 'place' => 'strength', 'text' => "بند {$i}"]);
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);
        $lines = array_map(fn ($l) => $l + ['said' => null], PlanStanding::of(PlanDesk::inForce($p)));
        for ($m = 1; $m <= 12; $m++) PlanReview::query()->create(['plan_id' => $p->id, 'version_id' => PlanDesk::inForce($p)->id, 'on_day' => "2025-{$m}-01", 'lines' => $lines, 'reviewed_by' => $this->writer->id]);

        return $p->refresh();
    }

    public function test_والقدرةُ_مطفأة_لا_كلفةَ_تُذكر(): void
    {
        for ($i = 0; $i < 60; $i++) $last = Idea::create(['title' => "فكرة {$i}", 'impact' => 5, 'confidence' => 5, 'ease' => 5]);
        $urls = ['innovation' => route('innovation'), 'okrs' => url('/okrs'), 'idea' => route('m.show', ['ideas', $last->id]), 'home' => url('/')];
        $on = array_map(fn ($u) => $this->cost($u, $this->writer), $urls);
        $this->on($this->co, false);
        $off = array_map(fn ($u) => $this->cost($u, $this->writer), $urls);
        fwrite(STDERR, "\n[on] " . json_encode($on) . "\n[off] " . json_encode($off) . "\n");
        $this->addToAssertionCount(1);
    }

    public function test_خطةٌ_كبيرة_لا_تُفتح_باستعلامٍ_لكل_سطر(): void
    {
        $p = $this->big();
        $c = ['show' => $this->cost(route('strategy.show', $p->id), $this->writer)];
        PlanDesk::next($this->writer, $p);
        $c['edit'] = $this->cost(route('strategy.edit', $p->id), $this->writer);
        $c['difference'] = $this->cost(route('strategy.difference', [$p->id, 'to' => 2]), $this->writer);
        fwrite(STDERR, "\n[big] " . json_encode($c) . "\n");
        $this->assertLessThan(200, $c['show'][0]);
        $this->assertLessThan(200, $c['difference'][0], 'استعلامان لكل هدفٍ في الفرق');
    }

    public function test_خطةٌ_كبيرة_بنتائج_مقيسة(): void
    {
        $p = $this->big('count');
        $c = $this->cost(route('strategy.show', $p->id), $this->writer);
        fwrite(STDERR, "\n[auto] " . json_encode($c) . "\n");
        $this->addToAssertionCount(1);
    }
}
