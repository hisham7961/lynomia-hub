<?php

namespace Tests\Feature\Group;

use App\Models\Company;
use App\Models\Strategy\CapitalOption;
use App\Models\User;
use App\Support\Group\Runs;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalOrder;
use App\Support\Insights\Strategy\Capital\GroupComparison;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Tests\TestCase;

/** E-035: من لا يرى شركةً لا يرى لها أثراً، لا في مجموعٍ ولا في رتبة */
class CapitalTest extends TestCase
{
    use ConsolidationFixture;

    private const WITH = ['okrs' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1, 'fieldsec' => 1], 'ideas' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub, $this->stranger] as $c) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $c->id, true, 'تجربة');
    }

    private function option(User $by, Company $c, string $title, string $need, ?string $back, string $currency = 'KWD'): CapitalOption
    {
        return CapitalDesk::write($by, (string) $c->id, ['act' => 'start', 'title' => $title, 'need' => $need, 'yearly_return' => $back, 'currency' => $currency, 'basis' => 'estimated', 'source' => 'دراسةُ مايو']);
    }

    /** @return array<string, mixed> */
    private function ordered(?string $available = null): array
    {
        return CapitalOrder::of(CapitalOption::query()->orderBy('id')->get()->toBase(), 'KWD', $available === null ? null : BigDecimal::of($available), '2026-07-15');
    }

    public function test_a_company_one_does_not_see_touches_neither_the_total_nor_the_rank(): void
    {
        $this->option($this->owner, $this->head, 'مخزنٌ جديد', '100000', '20000');      // ٥ سنين
        $this->option($this->owner, $this->sub, 'خطُّ تعبئة', '654321', '654321');        // سنة
        $all = $this->actingAs($this->member(null, self::WITH))->get('/capital')->assertOk();
        $all->assertSeeInOrder(['خطُّ تعبئة', '<b>1</b>', 'مخزنٌ جديد', '<b>2</b>'], false)->assertSee('754,321.000');
        $one = $this->actingAs($this->member([$this->head], self::WITH))->get('/capital?available=700000')->assertOk();
        $one->assertSeeInOrder(['مخزنٌ جديد', '<b>1</b>'], false)->assertDontSee('<b>2</b>', false)->assertSee('600,000.000')->assertDontSee('754,321')->assertDontSee('654,321')->assertDontSee('خطُّ تعبئة')->assertDontSee('المصنع');
        $this->actingAs($this->member([$this->head], self::WITH))->get('/capital?company=' . $this->sub->id)->assertNotFound();
        $this->actingAs($this->member(null, ['okrs' => []] + self::WITH))->get('/capital')->assertForbidden();
        $hidden = $this->actingAs($this->member(null, self::WITH, ['field_rules' => ['projects' => ['budget' => 'hide']]]))->get('/capital?available=700000')->assertOk();
        $hidden->assertSee('خطُّ تعبئة')->assertDontSee('654,321')->assertDontSee('<b>1</b>', false)->assertDontSee('754,321');
        CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $this->sub->id, false, 'تجربة');
        $this->actingAs($this->owner)->get('/capital')->assertDontSee('خطُّ تعبئة')->assertDontSee('754,321');
    }

    public function test_the_order_says_what_it_does_not_know(): void
    {
        $this->option($this->owner, $this->head, 'أ', '1000', '300');
        $this->option($this->owner, $this->head, 'ب', '1000', null);
        $this->option($this->owner, $this->head, 'ج', '500', '150');       // كالأوّل
        $this->option($this->owner, $this->head, 'د', '1000', '0');
        $this->option($this->owner, $this->head, 'هـ', '0', '10');
        $o = $this->ordered('1200');
        $this->assertSame([['هـ', 1, '0.0', true], ['أ', 2, '3.3', true], ['ج', 2, '3.3', false], ['ب', null, null, null], ['د', null, null, null]], array_map(fn ($r) => [$r['option']->title, $r['rank'], $r['years'], $r['fits']], $o['rows']));
        $this->assertSame(['3500.000', '200.000'], [$o['total'], $o['left']]);
        $this->option($this->owner, $this->head, 'و', '10', '10', 'USD');
        $o = $this->ordered('1200');
        $this->assertNull($o['total']);
        $this->assertCount(1, $o['missing']);
        $usd = collect($o['rows'])->firstWhere('option.title', 'و');
        $this->assertSame([2, null, null], [$usd['rank'], $usd['need'], $usd['fits']]);   // الرتبةُ نسبةٌ لا تتبع العملة
        $this->rate('USD', 'KWD', '0.300', '2026-07-10');
        $this->assertSame('3503.000', $this->ordered()['total']);
    }

    public function test_another_person_decides(): void
    {
        $w = $this->member(null, self::WITH, ['flags' => ['approve' => 1]]);
        $o = $this->option($w, $this->head, 'مخزن', '1000', '300');
        $go = fn (User $u, string $to = 'taken') => $this->actingAs($u)->post("/capital/{$o->id}", ['to' => $to, 'reason' => 'أولى من غيره']);
        $go($w)->assertForbidden();
        $second = $this->member(null, self::WITH, ['flags' => ['approve' => 1]]);
        $second->forceFill(['password_set_by' => $w->id])->save();
        $go($second->fresh())->assertForbidden();
        $go($this->member(null, self::WITH))->assertForbidden();
        $go($this->member([$this->sub], self::WITH, ['flags' => ['approve' => 1]]))->assertNotFound();
        $go($this->owner, 'withdrawn')->assertForbidden();
        $go($this->owner)->assertRedirect();
        $this->assertSame(['taken', (string) $this->owner->id], [$o->fresh()->state, $o->fresh()->closed_by]);
        $go($this->owner, 'declined')->assertSessionHasErrors('reason');
        $this->assertSame('taken', $o->fresh()->state);
        $this->expectException(\LogicException::class);
        $o->fresh()->update(['need' => '1']);
    }

    public function test_a_comparison_comes_from_the_approved_and_for_who_reads_all_of_it(): void
    {
        $this->ready($this->owner);
        $r = $this->submitted($this->owner);
        $u = $this->member(null, self::WITH);
        $this->assertSame([], GroupComparison::of($u));   // لم تُعتمد
        $by = $this->member(null, [], ['flags' => ['approve' => 1]]);
        Runs::decide($by, (string) $r->id, 'approve', $r->hash, null);
        [$g] = GroupComparison::of($u);
        $this->assertSame([['القابضة', '200.000', '200.000', '100.0'], ['المصنع', '250.000', '100.000', '40.0'], ['المجموعة، بعد استبعاد ما بينها', '350.000', '300.000', '85.7']], array_map(fn ($x) => [$x['name'], $x['figures']['income'], $x['figures']['profit'], $x['margin']], $g['rows']));
        $this->actingAs($u)->get('/capital')->assertSee('مجموعة الواحة')->assertSee('85.7%');
        $this->actingAs($this->member([$this->head], self::WITH))->get('/capital')->assertOk()->assertDontSee('مجموعة الواحة')->assertDontSee('85.7%')->assertDontSee('350.000');
        $this->actingAs($this->member(null, self::WITH + ['banks' => ['v' => 1]]))->get('/capital')->assertOk()->assertDontSee('85.7%');
        CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $this->sub->id, false, 'تجربة');
        $this->assertSame([], GroupComparison::of($u));
    }

    public function test_before_its_migration_the_door_is_shut_and_nothing_points_to_it(): void
    {
        $offered = fn () => \App\Support\Platform\InformationArchitecture::make()->guard('capital', $this->owner->fresh());
        $this->assertTrue($offered());
        foreach (['strategic_capital_options'] as $t) \Illuminate\Support\Facades\Schema::drop($t);
        \App\Support\Platform\SchemaCache::flush();
        $this->assertFalse($offered());
        $this->actingAs($this->owner)->get('/capital')->assertNotFound();
    }
}
