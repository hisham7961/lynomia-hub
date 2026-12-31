<?php

namespace Tests\Feature\Review37;

use App\Models\Decision;
use App\Models\User;
use App\Support\Insights\Decisions\DecisionCase;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** مراجعةُ الدفعة ٣٧ — عقودُ الهاتف */
class PhoneContractsTest extends TestCase
{
    use InteractsWithMobileAuth, MirrorFixture;

    private const M = '/api/mobile/v1/ops';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-09-15 00:20:00');
        Cache::flush();
        $this->bootMirror();
        $this->synced($this->src, '2026-09-14 20:59:59');
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->bearer($this->mobileLogin($u, (string) $u->id)['access_token']));
    }

    private function decide(string $title, User $owner, string $review = '2026-10-01'): Decision
    {
        $d = Decision::create(['title' => $title, 'reason' => 'سبب', 'exec_id' => $owner->id, 'owner_id' => $owner->id, 'company_id' => $this->co->id]);
        $this->actingAs($this->owner);
        DecisionCase::draft($this->owner, $d, function ($round) use ($review) {
            $one = DecisionCase::saveOption($round, null, ['name' => 'خيار', 'gain' => '900.125', 'worst' => '10', 'cash_need' => '100']);
            $round->update(['measure' => 'الإيراد', 'measure_unit' => 'د.ك', 'expected_value' => '200.500', 'tolerance' => '10', 'review_on' => $review, 'chosen_option_id' => $one->id, 'chosen_why' => 'لأنه']);
        });
        DecisionCase::agree($this->owner, $d);

        return $d;
    }

    public function test_the_days_add_up_to_the_figure_with_refunds_and_month_ends(): void
    {
        $this->invoice('2026-08-31', '100.125', [[null, '100.125']]);
        $this->invoice('2026-08-31', '-20.500', [[null, '-20.500']], ['move_type' => 'out_refund']);
        $this->invoice('2026-09-01', '-300.001', [[null, '-300.001']], ['move_type' => 'out_refund']);
        $this->invoice('2026-09-14', '40.375', [[null, '40.375']]);
        $this->order('2026-09-14', [[null, '7.007']]);
        foreach (['sales.confirmed', 'sales.invoiced'] as $metric) {
            $r = $this->as($this->owner)->getJson(self::M . '/sales?' . http_build_query(['company' => $this->co->id, 'metric' => $metric, 'period' => 'custom', 'from' => '2026-08-31', 'to' => '2026-09-14']))->assertOk()->json('data');
            if ($r['filters']['metric'] !== $metric) $this->fail("مؤشّر {$metric} غير معروف: " . json_encode($r['metrics']));
            $sum = BigDecimal::zero();
            foreach ($r['days'] as $d) if ($d['day'] >= '2026-08-31') $sum = $sum->plus($d['value']);
            $this->assertTrue($sum->isEqualTo($r['answer']['current']), "{$metric}: {$sum} والرأس {$r['answer']['current']}");
            $this->assertSame('2026-09-14', end($r['days'])['day'], 'أمسِ الرياض بعد منتصف الليل بدقائق');
        }
    }

    public function test_the_days_are_refused_where_the_amount_is_hidden_or_the_scope_is_own(): void
    {
        $this->order('2026-09-10', [[null, '41.125']]);
        foreach ([['field_rules' => ['fin' => ['total' => 'hide']]], ['field_rules' => ['fin' => ['amount' => 'hide']]], ['scope' => 'proj']] as $i => $role) {
            $body = $this->as($this->reader([$this->co->id], ['fin' => ['v' => 1]], $role))->getJson(self::M . '/sales?company=' . $this->co->id)->getContent();
            $this->assertStringNotContainsString('41.125', $body, "قارئ {$i}");
            $this->assertStringNotContainsString('"day":', $body, "قارئ {$i}");
        }
    }

    public function test_one_limited_to_projects_counts_and_opens_what_the_web_scope_gives(): void
    {
        $far = $this->decide('قرارُ غيره', $this->owner);
        $me = $this->reader([$this->co->id], ['decisions' => ['v' => 1]], ['scope' => 'proj']);
        $mine = $this->decide('قراري', $me);
        $this->travelTo('2026-10-02 09:00:00');
        $see = hub_scope(Decision::query(), 'decisions', $me)->pluck('id')->sort()->values()->all();
        $d = $this->as($me)->getJson(self::M . '/decisions')->assertOk()->json('data');
        $ids = array_column($d['items'], 'id');
        sort($ids);
        $this->assertSame([$see, count($see), count($see)], [$ids, $d['count'], $d['due']]);
        foreach ([$far, $mine] as $one) $this->getJson(self::M . "/decisions/{$one->id}")->assertStatus(in_array($one->id, $see, true) ? 200 : 404);
    }

    public function test_the_list_costs_the_same_for_two_and_forty(): void
    {
        $n = function (): int {
            Cache::flush();
            $this->as($this->owner)->getJson(self::M . '/decisions');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::M . '/decisions')->assertOk();

            return count(DB::getQueryLog());
        };
        foreach ([1, 2] as $i) $this->decide("ق{$i}", $this->owner);
        $few = $n();
        foreach (range(3, 40) as $i) $this->decide("ق{$i}", $this->owner);
        $this->assertLessThanOrEqual($few, $n());
    }

    public function test_companies_whose_days_are_unknown_are_named_even_when_one_is_left_to_draw(): void
    {
        $b = $this->company('شركة باء');
        $this->source($b, 'KWD', 2);
        $this->order('2026-09-14', [[null, '70.250']]);
        $d = $this->as($this->owner)->getJson(self::M . '/companies')->assertOk()->json('data');
        $this->assertSame([], $d['sets']);
        $this->assertSame(['شركة باء'], $d['silent']);
        $this->actingAs($this->owner)->get('/ceo')->assertOk()->assertSee('بلا أيّامٍ معروفةٍ بعد: شركة باء');
    }

    public function test_the_currency_of_a_decision_is_a_code_as_the_contract_shows(): void
    {
        $d = $this->decide('ق', $this->owner);
        $this->as($this->owner)->getJson(self::M . "/decisions/{$d->id}")->assertOk()->assertJsonPath('data.currency', 'KWD')->assertJsonPath('data.currency_label', 'د.ك');
    }
}
