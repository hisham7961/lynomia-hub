<?php

namespace Tests\Feature\Law;

use App\Models\Company;
use App\Models\LawRuleVersion;
use App\Models\LegalEntity;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Simulation;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** أثرُ المسودة قبل اعتمادها (E-073): على ما هو مكتوب، بلا حفظ، وما لا يُعرف يبقى «لا نعرف» */
class SimulationTest extends TestCase
{
    use RefreshDatabase, RuleFixture;

    private LegalEntity $firm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        CompanyFeatures::set($this->owner, Simulation::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->linked($this->firm = $this->entity(), $this->co);
    }

    /** نسخةٌ ساريةٌ تنطبق من سبعةٍ فأكثر، ومسودةٌ بعدها من عشرين */
    private function next(string $from = '20', array $more = []): LawRuleVersion
    {
        $this->coverage();
        $now = $this->passed($this->ready());
        $this->actingAs($this->writer);

        return $this->written(RuleDesk::next($this->writer, $now->rule), $more + ['expression' => ['test' => ['input' => 'employees', 'of' => 'one', 'op' => '>=', 'values' => [$from]]], 'from' => '2027-03-01']);
    }

    private function change(LawRuleVersion $v): string
    {
        return Simulation::of($this->writer, $v)['rows'][0]['change'];
    }

    public function test_it_says_what_changes_and_saves_nothing(): void
    {
        $this->fact($this->firm, 'employee_count', ['count' => '9'], '2027-01-01');
        $v = $this->next();
        $all = fn () => array_map(fn (string $t) => DB::table($t)->orderBy('id')->get()->toJson(), ['law_rule_versions', 'law_rules', 'legal_entity_facts', 'legal_entities', 'compliance_items']);
        $was = $all();
        $audits = DB::table('audits')->count();
        $of = Simulation::of($this->writer, $v);
        $this->assertSame([null, true, 1, '2027-03-10'], [$of['why'], $of['covered'], $of['now']?->no, $of['day']]);
        $x = $of['rows'][0];
        $this->assertSame(['changed', 'yes', 'no', []], [$x['change'], $x['before'], $x['after'], $x['says']]);
        $this->assertSame('فعلٌ تجريبيّ', array_values($x['was'])[0]);
        $this->actingAs($this->writer)->get(route('law.rules.compare', $v->id))->assertOk()->assertSee('يتغيّر')->assertSee(Simulation::NOT_A_VERDICT);
        $this->assertSame([$was, $audits], [$all(), DB::table('audits')->count()]);
        $this->get(route('law.rules.version', $v->id))->assertOk()->assertSee(route('law.rules.compare', $v->id));
    }

    public function test_the_same_answer_with_another_saying_is_a_change_and_the_same_is_not(): void
    {
        $this->fact($this->firm, 'employee_count', ['count' => '30'], '2027-01-01');
        $v = $this->next();
        $this->assertSame('same', $this->change($v));
        $v = $this->written($v, ['expression' => $v->expression, 'outcome' => ['what' => 'فعلٌ آخر'], 'from' => '2027-03-01']);
        $this->assertSame('changed', $this->change($v));
    }

    public function test_unknown_stays_unknown(): void
    {
        $v = $this->next();
        $x = Simulation::of($this->writer, $v)['rows'][0];
        $this->assertSame(['unknown', 'unknown', 'unknown'], [$x['change'], $x['before'], $x['after']]);
        $this->assertArrayHasKey('عدد الموظفين', $x['missing']);
        $this->assertStringContainsString('لم يُكتب متى تنطبق', (string) Simulation::of($this->writer, RuleDesk::start($this->writer, $this->pack, 'duty'))['why']);
    }

    public function test_an_uncovered_country_is_never_said_to_be_unchanged(): void
    {
        $this->fact($this->firm, 'employee_count', ['count' => '3'], '2027-01-01');
        $of = Simulation::of($this->writer, $this->ready());
        $this->assertSame([false, 'unknown', 'unknown', 'no'], [$of['covered'], $of['rows'][0]['change'], $of['rows'][0]['before'], $of['rows'][0]['after']]);
    }

    public function test_a_private_fact_is_not_told_through_the_change(): void
    {
        $this->fact($this->firm, 'share_capital', ['amount' => '771234', 'currency' => 'KWD'], '2027-01-01');
        $v = $this->next('20', ['expression' => ['test' => ['input' => 'capital.issued', 'of' => 'one', 'op' => '>=', 'values' => ['1000'], 'unit' => 'KWD']]]);
        $this->fact($this->firm, 'employee_count', ['count' => '9'], '2027-01-01');
        $x = Simulation::of($this->person(), $v)['rows'][0];
        $this->assertSame(['hidden', 'hidden', []], [$x['change'], $x['after'], $x['says']]);
        $sees = $this->writer;
        $this->assertSame('yes', Simulation::of($sees, $v)['rows'][0]['after']);
        $this->assertStringNotContainsString('771234', $this->actingAs($sees)->get(route('law.rules.compare', $v->id))->assertOk()->getContent());
    }

    public function test_it_is_closed_to_another_company_to_who_has_no_right_and_when_off(): void
    {
        $this->fact($this->firm, 'employee_count', ['count' => '9'], '2027-01-01');
        $v = $this->next();
        $this->linked($theirs = $this->entity(['name_ar' => 'كيانُ الشقيقة']), $this->sister);
        $this->assertNotContains((string) $theirs->id, array_column(Simulation::of($this->writer, $v)['rows'], 'id'));
        foreach ([$this->person(self::READ, [$this->sister->id]), $this->person(['v' => 1]), $this->person([])] as $u) foreach (['compare' => [$v->id], 'entering' => []] as $page => $with) $this->actingAs($u)->get(route('law.rules.' . $page, $with))->assertForbidden();
        CompanyFeatures::set($this->owner, Simulation::FEATURE, (string) $this->co->id, false, 'تجربة');
        foreach (['compare' => [$v->id], 'entering' => []] as $page => $with) $this->actingAs($this->writer)->get(route('law.rules.' . $page, $with))->assertForbidden();
        $this->get(route('law.rules.version', $v->id))->assertOk()->assertDontSee(route('law.rules.compare', $v->id));
    }

    public function test_the_queries_do_not_grow_with_the_entities(): void
    {
        $v = $this->next();
        $more = [];
        foreach (range(1, 6) as $i) {
            CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) ($c = Company::create(['name_ar' => "شركة $i", 'country' => 'الكويت', 'status' => 'نشطة']))->id, true, 'تجربة');
            foreach ([RuleScope::FEATURE, Simulation::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $c->id, true, 'تجربة');
            $more[$i] = $c;
        }
        $u = $this->person(self::WRITE, [(string) $this->co->id, ...array_map(fn (Company $c) => (string) $c->id, $more)]);
        $count = function () use ($v, $u): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Simulation::of($u->fresh(), $v);

            return count(DB::getQueryLog());
        };
        $one = $count();
        foreach ($more as $i => $c) {
            $this->linked($e = $this->entity(['name_ar' => "كيان $i"]), $c);
            $this->fact($e, 'employee_count', ['count' => (string) ($i * 5)], '2027-01-01');
        }
        $this->assertLessThanOrEqual($one, $count());
        $this->assertCount(7, Simulation::of($u, $v)['rows']);
    }

    public function test_before_entering_a_country_it_lists_what_approved_rules_ask_or_says_we_do_not_know(): void
    {
        $this->ready(['title' => 'مسودةٌ لا تُقال']);
        $page = fn (string $c) => $this->actingAs($this->writer)->get(route('law.rules.entering', ['country' => $c]));
        foreach (['KW', 'FR'] as $c) $page($c)->assertOk()->assertSee('لا نعرف ما يلزم في')->assertDontSee('مسودةٌ لا تُقال');
        $this->coverage();
        $v = $this->passed($this->ready());
        $page('KW')->assertOk()->assertSee('عدد الموظفين')->assertSee('KW-' . $v->rule->no)->assertSee('نصٌّ تجريبيّ')->assertDontSee('مسودةٌ لا تُقال');
        $page('ZZ')->assertNotFound();
        $this->get(route('law.rules.packs'))->assertOk()->assertSee(route('law.rules.entering'));
        $this->actingAs($this->second);
        $this->unasked(fn () => RuleDesk::withdraw($this->second, $v->fresh(), 'تبيّن أنّها خطأ'));
        $page('KW')->assertOk()->assertDontSee('قاعدةٌ تجريبية');
    }
}
