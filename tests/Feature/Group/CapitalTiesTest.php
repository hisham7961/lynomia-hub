<?php

namespace Tests\Feature\Group;

use App\Models\Company;
use App\Models\Strategy\CapitalOption;
use App\Models\Strategy\CapitalTie;
use App\Models\User;
use App\Support\Group\Runs;
use App\Support\Insights\Strategy\Capital\CapitalBook;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalTies;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Strategy\DeclaredShape;
use Tests\TestCase;

/** E-035: صلاتُ الخيارات وتعديلُها، وما تطلبه بجانب قوائم المجموعة، ولا أثرَ لما لا يُرى */
class CapitalTiesTest extends TestCase
{
    use ConsolidationFixture, DeclaredShape;

    private const WITH = ['okrs' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1, 'fieldsec' => 1], 'ideas' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub, $this->stranger] as $c) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $c->id, true, 'تجربة');
    }

    private function option(Company $c, string $title, string $need, ?string $back, ?User $by = null): CapitalOption
    {
        return CapitalDesk::write($by ?? $this->owner, (string) $c->id, $this->in($title, $need, $back));
    }

    /** @return array<string, mixed> */
    private function in(string $title, string $need, ?string $back): array
    {
        return ['act' => 'start', 'title' => $title, 'need' => $need, 'yearly_return' => $back, 'currency' => 'KWD', 'basis' => 'estimated', 'source' => 'دراسةُ مايو'];
    }

    private function tie(CapitalOption $a, CapitalOption $b, string $kind, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->post('/capital', ['do' => 'tie', 'first' => $a->id, 'second' => $b->id, 'kind' => $kind, 'note' => '']);
    }

    /** @return array{0: array<string, ?bool>, 1: ?string, 2: ?string} */
    private function fits(string $available, ?User $u = null): array
    {
        $o = CapitalBook::of($u ?? $this->owner, $available)['order'];

        return [collect($o['rows'])->mapWithKeys(fn ($r) => [$r['option']->title => $r['fits']])->all(), $o['total'], $o['left']];
    }

    public function test_ties_enter_the_sum_and_what_fits(): void
    {
        $a = $this->option($this->head, 'أ', '100', '100');
        $b = $this->option($this->head, 'ب', '100', '50');
        $c = $this->option($this->sub, 'ج', '300', '100');
        $d = $this->option($this->sub, 'د', '50', null);
        $this->assertSame([['أ' => true, 'ب' => true, 'ج' => false, 'د' => null], '550.000', '50.000'], $this->fits('250'));
        $this->tie($a, $b, 'same')->assertSessionHasNoErrors();
        $this->assertSame([['أ' => true, 'ب' => true, 'ج' => false, 'د' => null], '450.000', '150.000'], $this->fits('250'));
        $this->tie($a, $d, 'needs')->assertSessionHasNoErrors();       // يلزمه ما لا رتبةَ له: يُؤخذ معه
        $this->assertSame([['أ' => true, 'ب' => true, 'ج' => false, 'د' => true], '450.000', '100.000'], $this->fits('250'));
        $this->assertSame([['أ' => false, 'ب' => false, 'ج' => false, 'د' => null], '450.000', '120.000'], $this->fits('120'));
        $this->tie($c, $a, 'either')->assertSessionHasNoErrors();
        [$f, $total, $left] = $this->fits('900');
        $this->assertSame([false, null, '750.000'], [$f['ج'], $total, $left]);
        $this->actingAs($this->owner)->get('/capital?available=900')->assertOk()->assertSee('لا مجموع: «ج» أو «أ»، لا كلاهما')->assertSee('بديلٌ عن «أ»')->assertSee('يلزمه «د»')->assertSee('يقوم عليه «أ»');
        $this->tie($b, $a, 'needs')->assertSessionHasErrors('second');
        $this->tie($a, $a, 'needs')->assertSessionHasErrors('second');
        // رُدّ ما يقوم عليه
        $other = $this->member(null, self::WITH, ['flags' => ['approve' => 1]]);
        CapitalDesk::close($other, $d->id, 'declined', 'لا حاجة', CapitalTies::print($d, CapitalTies::of([(string) $this->head->id, (string) $this->sub->id])));
        $this->assertFalse($this->fits('900')[0]['أ']);
        $this->assertTrue($this->fits('900')[0]['ج']);
        $t = CapitalTie::query()->where('kind', 'needs')->sole();
        $this->actingAs($this->owner)->post('/capital', ['do' => 'untie', 'tie' => $t->id])->assertSessionHasNoErrors();
        $this->assertTrue($this->fits('900')[0]['أ']);
    }

    public function test_one_thing_at_two_amounts_has_no_sum_and_one_taken_is_not_counted_twice(): void
    {
        $a = $this->option($this->head, 'أ', '100', '100');
        $b = $this->option($this->head, 'ب', '120', '50');
        $this->tie($a, $b, 'same');
        $this->assertSame([['أ' => null, 'ب' => null], null, '900.000'], $this->fits('900'));
        $other = $this->member(null, self::WITH, ['flags' => ['approve' => 1]]);
        $this->actingAs($other)->post("/capital/{$a->id}", ['to' => 'taken', 'reason' => 'أولى'])->assertSessionHasErrors('reason');     // لم يرَ الصلة
        $this->post("/capital/{$a->id}", ['to' => 'taken', 'reason' => 'أولى', 'ties' => CapitalTies::print($a, CapitalTies::of([(string) $this->head->id]))])->assertSessionHasNoErrors();
        $this->assertSame([['ب' => false], '0.000', '900.000'], $this->fits('900'));
        $this->actingAs($this->owner)->get('/capital')->assertSee('هو نفسُه «أ»، وأُخذ به');
    }

    public function test_a_tie_to_a_company_one_does_not_see_is_not_hinted_at(): void
    {
        $a = $this->option($this->head, 'مخزن', '100', '50');
        $z = $this->option($this->sub, 'خطُّ تعبئة', '654321', '654321');
        $this->tie($a, $z, 'needs')->assertSessionHasNoErrors();
        $one = $this->member([$this->head], self::WITH, ['flags' => ['approve' => 1]]);
        $this->assertSame([['مخزن' => true], '100.000', '50.000'], $this->fits('150', $one));
        $page = $this->actingAs($one)->get('/capital?available=150')->assertOk()->assertDontSee('خطُّ تعبئة')->assertDontSee('يلزمه «')->getContent();
        $this->assertStringContainsString('name="ties" value=""', $page);
        $tie = CapitalTie::sole();
        $this->post('/capital', ['do' => 'untie', 'tie' => $tie->id])->assertNotFound();
        $this->tie($a, $z, 'either', $one)->assertNotFound();
        $this->assertStringNotContainsString((string) $z->id, (string) DB::table('audits')->where('company_id', $this->head->id)->get()->toJson());
        $this->actingAs($one)->post("/capital/{$a->id}", ['to' => 'taken', 'reason' => 'أولى', 'ties' => ''])->assertSessionHasNoErrors();
        $reads = $this->member(null, ['okrs' => ['v' => 1]] + self::WITH);
        $this->actingAs($reads)->post('/capital', ['do' => 'untie', 'tie' => $tie->id])->assertForbidden();
        $this->assertNull($tie->fresh()->ended_at);
    }

    public function test_the_writer_writes_another_in_its_place_and_a_decision_on_the_old_falls(): void
    {
        $w = $this->member(null, self::WITH, ['flags' => ['approve' => 1]]);
        $a = $this->option($this->head, 'مخزن', '100', '50', $w);
        $b = $this->option($this->sub, 'خط', '10', '5');
        $this->tie($a, $b, 'needs');
        $send = fn (User $u) => $this->actingAs($u)->post('/capital', ['do' => 'rewrite', 'option' => $a->id] + $this->in('مخزنٌ أكبر', '900', '50'));
        $send($this->owner)->assertForbidden();
        $send($this->member([$this->sub], self::WITH))->assertNotFound();
        $this->actingAs($w)->get('/capital?edit=' . $a->id)->assertOk()->assertSee('اكتب «مخزن» من جديد')->assertSee('value="100.000"', false);
        $send($w)->assertSessionHasNoErrors();
        $new = CapitalOption::query()->where('title', 'مخزنٌ أكبر')->sole();
        $this->assertSame(['replaced', (string) $a->id, '100.000'], [$a->fresh()->state, $new->replaces, $a->fresh()->need]);
        $this->assertSame([(string) $new->id], array_map(fn ($t) => $t->first_id, CapitalTies::of([(string) $this->head->id, (string) $this->sub->id])));
        $this->actingAs($this->owner)->post("/capital/{$a->id}", ['to' => 'taken', 'reason' => 'نعم'])->assertSessionHasErrors('reason');
        $send($w)->assertSessionHasErrors('title');
        $this->assertSame(3, CapitalOption::count());
    }

    private function approved(): void
    {
        $this->ready($this->owner);
        $r = $this->submitted($this->owner);
        Runs::decide($this->member(null, [], ['flags' => ['approve' => 1]]), (string) $r->id, 'approve', $r->hash, null);
    }

    public function test_what_options_ask_for_stands_beside_the_statements_for_who_reads_them_all(): void
    {
        $this->approved();
        $a = $this->option($this->head, 'مخزن', '100', '50');
        $z = $this->option($this->sub, 'خط', '30', '5');
        $u = $this->member(null, self::WITH);
        $rows = fn (User $u) => array_map(fn ($x) => [$x['name'], $x['options']['count'], $x['options']['need']], CapitalBook::of($u)['comparisons'][0]['rows'] ?? []);
        $this->assertSame([['القابضة', 1, '100.000'], ['المصنع', 1, '30.000'], ['المجموعة، بعد استبعاد ما بينها', 2, '130.000']], $rows($u));
        $g = CapitalBook::of($u)['comparisons'][0]['rows'][0];
        $this->assertSame((string) \Brick\Math\BigDecimal::of(10000)->dividedBy($g['figures']['equity'], 1, \Brick\Math\RoundingMode::HalfUp), $g['options']['of_equity']);
        $this->tie($a, $z, 'either');
        $this->assertSame([2, null], [$rows($u)[2][1], $rows($u)[2][2]]);
        $d = $this->declared($this->phone($u)->getJson('/api/mobile/v1/ops/strategy/capital?available=100'), 'mobile.ops.strategy.capital');
        $this->assertSame([2, 'مجموعة الواحة', null, true], [count($d['options']), $d['groups'][0]['name'], $d['total'], $d['groups'][0]['rows'][2]['whole']]);
        $this->phone($u)->getJson('/api/mobile/v1/ops/strategy/capital?available=abc')->assertStatus(422);
        $one = $this->member([$this->head], self::WITH);
        $d = $this->declared($this->phone($one)->getJson('/api/mobile/v1/ops/strategy/capital'), 'mobile.ops.strategy.capital');
        $this->assertSame([[], 1, '100.000', []], [$d['groups'], count($d['options']), $d['total'], $d['options'][0]['ties']]);
        $hidden = $this->member(null, self::WITH, ['field_rules' => ['projects' => ['budget' => 'hide']]]);
        $res = $this->phone($hidden)->getJson('/api/mobile/v1/ops/strategy/capital?available=100');
        $d = $this->declared($res, 'mobile.ops.strategy.capital');
        $this->assertSame([true, null, null], [$d['money_hidden'], $d['options'][0]['need'], $d['groups'][0]['rows'][0]['options']]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($hidden)->get('/capital')->assertOk()->assertDontSee('تطلبه خياراتُها');
        $this->phone($this->member(null, ['okrs' => []] + self::WITH))->getJson('/api/mobile/v1/ops/strategy/capital')->assertForbidden();
        foreach ([$this->head, $this->sub, $this->stranger] as $c) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $c->id, false, 'تجربة');
        $this->phone($u)->getJson('/api/mobile/v1/ops/strategy/capital')->assertForbidden();
    }

    public function test_before_its_migration_the_page_works_without_ties(): void
    {
        $a = $this->option($this->head, 'مخزن', '100', '50');
        Schema::drop('strategic_capital_ties');
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->owner)->get('/capital')->assertOk()->assertSee('مخزن')->assertDontSee('اربط خيارين')->assertDontSee('عدّله');
        $this->tie($a, $a, 'same')->assertNotFound();
        $this->actingAs($this->member(null, self::WITH, ['flags' => ['approve' => 1]]))->post("/capital/{$a->id}", ['to' => 'taken', 'reason' => 'نعم'])->assertSessionHasNoErrors();
    }
}
