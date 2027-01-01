<?php

namespace Tests\Feature\Review36;

use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Workforce\Acting;
use App\Support\Ai\Workforce\Roles;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\Simulation;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Law\FilingFixture;
use Tests\TestCase;

class UpgradeAndSimulationTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    /** بصمةُ كلِّ جدول، عدا عدّادِ الزيارات العامّ @return array<string, string> */
    private function all(): array
    {
        $out = [];
        foreach (Schema::getTableListing(DB::getDatabaseName() === ':memory:' ? null : DB::getDatabaseName(), false) as $t) {
            if (in_array($t, ['cache', 'cache_locks', 'sessions', 'page_visits', 'http_metric_buckets'], true)) continue;
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r))->sort()->values()->all();
            $out[$t] = count($rows) . ':' . sha1(implode("\n", $rows));
        }

        return $out;
    }

    public function test_the_simulation_leaves_every_table_and_the_audit_as_they_were(): void
    {
        CompanyFeatures::set($this->owner, Simulation::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->fact($this->firm, 'employee_count', ['count' => '9'], '2027-01-01');
        $this->coverage();
        $now = $this->passed($this->ready());
        $this->actingAs($this->writer);
        $v = $this->written(RuleDesk::next($this->writer, $now->rule), ['expression' => ['test' => ['input' => 'employees', 'of' => 'one', 'op' => '>=', 'values' => ['20']]], 'from' => '2027-03-01']);
        $this->get(route('law.rules.version', $v->id))->assertOk();
        $was = $this->all();
        $this->assertGreaterThan(100, count($was));
        $this->get(route('law.rules.compare', $v->id))->assertOk()->assertSee('يتغيّر');
        $this->get(route('law.rules.entering', ['country' => 'KW']))->assertOk();
        $this->assertSame([], array_diff_assoc($this->all(), $was));
    }

    /** يومُ الترقية: القدراتُ مطفأة. لا قسمَ جديداً ولا لوحاً، والمخوَّلُ القديمُ كما كان */
    public function test_with_the_new_features_off_the_compliance_screens_are_as_they_were(): void
    {
        CompanyFeatures::set($this->owner, 'law.filings', (string) $this->co->id, false, 'تجربة');
        $old = $this->person(self::READ, null, ['matrix' => ['compliance' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]], 'flags' => ['approve' => 1, 'exp' => 1]]);
        $this->actingAs($old)->get(route('compliance.board', ['company' => $this->co->id]))->assertOk()->assertDontSee('التقديمات');
        $this->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('id="filings"', false);
        $this->get(route('m.export', 'compliance'))->assertOk();
        $this->phone($old)->getJson('/api/mobile/v1/ops/compliance?company=' . $this->co->id)->assertOk()->assertJsonMissing(['kind' => 'filing']);
        $this->phone($old)->getJson('/api/mobile/v1/ops/compliance/filings?company=' . $this->co->id)->assertForbidden();
    }

    /** الشيفرةُ قبل الهجرتين */
    public function test_the_code_works_before_both_migrations(): void
    {
        $this->coverage();
        $v = $this->passed($this->ready());
        Schema::drop('compliance_filings');
        Schema::table('law_rule_versions', fn ($t) => $t->dropColumn('drafted'));
        SchemaCache::flush();
        foreach ([['compliance.board', ['company' => $this->co->id, 'tab' => 'filings']], ['m.show', ['compliance', $this->item->id]], ['law.rules.packs', []], ['law.rules.pack', [$this->pack->id]], ['law.rules.version', [$v->id]]] as [$n, $w]) $this->actingAs($this->owner)->get(route($n, $w))->assertOk();
        $this->actingAs($this->writer);
        $this->assertSame('draft', $this->ready()->state);
        $this->phone($this->clerk)->getJson('/api/mobile/v1/ops/compliance?company=' . $this->co->id)->assertOk();
        $this->assertSame(0, \Artisan::call('hub:backup'), \Artisan::output());
    }

    /** يومان لم يتغيّر فيهما شيء: قراءاتُ المسؤول القانوني واحدة، فلا مسودةَ ولا تنبيهَ كلَّ يوم */
    public function test_two_quiet_days_read_the_same_to_the_officer(): void
    {
        $this->coverage();
        $this->passed($this->ready());
        $this->fact($this->firm, 'employee_count', ['count' => '9'], '2027-01-01');
        $this->duty(['title' => 'فات', 'due' => '2027-02-01']);
        $this->duty(['title' => 'قريب', 'due' => '2027-03-25']);
        $this->waiting();
        $lead = $this->person(self::READ, null, ['matrix' => ['compliance' => ['v' => 1], 'obligations' => ['v' => 1]], 'flags' => [AskPolicy::FLAG => 1]]);
        $read = function () use ($lead): string {
            $as = Acting::identity($lead->fresh(), (string) $this->co->id, Roles::all()['legal_officer']['skills']);
            $steps = new \Illuminate\Database\Eloquent\Collection();
            foreach (Roles::all()['legal_officer']['plan'] as [$k, $a]) {
                $res = AskToolRegistry::current()->run($k, $a, $as);
                $steps->push((new \App\Models\AiRunStep)->forceFill(['kind' => 'read', 'state' => 'done', 'skill' => $k, 'result' => $res, 'done_at' => now()]));
            }
            $this->assertTrue($steps->every(fn ($s) => $s->result['ok']));

            return \App\Support\Ai\Workforce\Readings::digest($steps);
        };
        $one = $read();
        $this->travel(1)->days();
        $this->assertSame($one, $read());
    }
}
