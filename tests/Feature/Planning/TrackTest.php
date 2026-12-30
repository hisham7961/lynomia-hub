<?php

namespace Tests\Feature\Planning;

use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\History;
use App\Support\Metrics\Planning\Track;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;

class TrackTest extends PlanningCase
{
    public function test_every_month_equals_the_sales_screen_and_the_income_statement_to_the_fils(): void
    {
        foreach (range(2, 9) as $i => $m) $this->rate('USD', 'KWD', '0.30' . $i, "2026-0{$m}-01");
        for ($i = 0; $i < 60; $i++) {
            $day = date('Y-m-d', strtotime('2026-03-01 UTC') + 86400 * (($i * 37) % 190));
            $usd = $i % 7 === 3;
            $this->order($day, [[null, $a = ($i * 13 + 5) . '.' . str_pad((string) ($i * 31 % 1000), 3, '0', STR_PAD_LEFT)], [null, '0.001']], ['currency_code' => $usd ? 'USD' : 'KWD', 'state' => $i % 11 === 0 ? 'draft' : 'sale']);
        }
        $u = $this->planner();
        $t = Track::for($u, $this->co->id, Basis::SALES);
        foreach (['2026-03', '2026-05', '2026-08'] as $m) {
            $a = SalesMetrics::compare($u, $this->q($m . '-01', $m . '-' . History::daysIn($m)));
            $this->assertSame('ok', $t->state);
            $this->assertTrue($t->actual($m)->toScale(3, \Brick\Math\RoundingMode::HalfUp)->isEqualTo($a->current), "{$m}: {$t->actual($m)} والشاشة {$a->current}");
        }

        $this->chart();
        $this->entry('2025-01-01', [[1, '10', '0'], [8, '0', '10']]);
        foreach (['2026-06', '2026-07'] as $i => $m) {
            $this->entry($m . '-10', [[2, '100.125', '0'], [4, '0', '100.125']]);
            $this->entry($m . '-30', [[5, '40.111', '0'], [3, '0', '40.111']]);
            $this->entry($m . '-30', [[6, '10.007', '0'], [7, '5', '0'], [1, '0', '15.007']]);
            $this->entry($m . '-11', [[4, (string) $i, '0'], [2, '0', (string) $i]]);   // مرتجع
        }
        $b = Books::for($u, $this->co->id);
        foreach (['2026-06', '2026-07'] as $m) {
            $fig = Statements::profit($b, DateRange::of($m . '-01', $m . '-' . History::daysIn($m)))['figures'];
            foreach ([Basis::INCOME => 'income', Basis::EXPENSE => 'expenses', Basis::PROFIT => 'net'] as $basis => $k) {
                $this->assertSame($fig[$k], $b->text(Track::for($u, $this->co->id, $basis)->actual($m)), "{$basis} {$m}");
            }
        }
    }

    public function test_two_companies_with_two_currencies_and_the_same_odoo_ids_stay_apart(): void
    {
        $other = $this->company('شركة باء');
        $src = $this->source($other, 'USD');
        $this->synced($src, '2026-09-09 20:59:59', '2023-01-01');
        $this->plan($other);
        $this->sales(array_fill(0, 20, 1000));
        $this->sales(array_fill(0, 20, 700), null, $src, 'USD');
        DB::table('odoo_sales_orders')->where('odoo_company_id', $src->id)->orderBy('odoo_id')->get(['id'])->each(fn ($r, $i) => DB::table('odoo_sales_orders')->where('id', $r->id)->update(['odoo_id' => 9001 + $i * 2]));

        $a = Track::for($this->owner, $this->co->id, Basis::SALES);
        $b = Track::for($this->owner, $other->id, Basis::SALES);
        $this->assertSame(['KWD', 'USD'], [$a->currency, $b->currency]);
        $this->assertTrue($a->actual('2026-05')->isEqualTo(1000) && $b->actual('2026-05')->isEqualTo(700));
        $this->assertTrue($b->forecast(1)['months'][0]['value']->isEqualTo(700));

        $mine = $this->planner();
        $this->assertSame('ok', Track::for($mine, $this->co->id, Basis::SALES)->state);
        $this->assertSame(Unavailable::NO_SOURCE, Track::for($mine, $other->id, Basis::SALES)->state, 'شركةٌ ليست له');
    }

    public function test_no_right_no_source_and_no_feature_each_say_their_own_reason(): void
    {
        $this->sales(array_fill(0, 20, 1000));
        $this->assertSame(Unavailable::NOT_PERMITTED, Track::for($this->reader([$this->co->id], ['tasks' => ['v' => 1]]), $this->co->id, Basis::SALES)->state);
        $this->assertSame(Unavailable::NOT_PERMITTED, Track::for($this->reader([$this->co->id]), $this->co->id, Basis::PROFIT)->state, 'المبيعاتُ لا تفتح الدفتر');
        $this->assertSame(Unavailable::NO_BOOKS, Track::for($this->planner(), $this->co->id, Basis::PROFIT)->state);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إطفاء');
        $this->assertSame(Unavailable::NO_SOURCE, Track::for($this->planner(), $this->co->id, Basis::SALES)->state);
    }

    public function test_a_month_missing_a_rate_is_unknown_and_a_source_that_stopped_forecasts_nothing(): void
    {
        $this->sales(array_fill(0, 20, 1000));
        $this->order('2026-09-02', [[null, '50']], ['currency_code' => 'USD', 'lines_subtotal' => '50']);
        $t = Track::for($this->planner(), $this->co->id, Basis::SALES);
        $this->assertNull($t->actual('2026-09'));
        $this->assertSame(Unavailable::MISSING_EXCHANGE_RATE, $t->forecast(2)['state']);

        DB::table('odoo_sales_orders')->where('currency_code', 'USD')->delete();
        $this->synced($this->src, '2026-08-20 20:59:59', '2023-01-01');
        $t = Track::for($this->planner(), $this->co->id, Basis::SALES);
        $this->assertSame('2026-08-20', $t->asOf);
        $this->assertSame(Unavailable::SOURCE_BEHIND, $t->forecast(2)['state']);
    }

    /** نصفُ شهرٍ لا يُتعلَّم منه: لو دخل سبتمبر (300 حتى اليوم التاسع) لنزل المتوقَّعُ */
    public function test_the_unfinished_month_is_never_learned_from(): void
    {
        $this->sales(array_fill(0, 24, 1000), '300');
        $f = Track::for($this->planner(), $this->co->id, Basis::SALES)->forecast(2);
        $this->assertSame(['2026-09', '2026-10'], array_column($f['months'], 'month'));
        // لا بيعَ قبل يوم 15 في الشهور الماضية، فما بقي من سبتمبر توقعُه كلُّه
        $this->assertTrue($f['months'][0]['value']->isEqualTo(1300));
        $this->assertTrue($f['months'][1]['value']->isEqualTo(1000));
        $this->assertSame(MetricRegistry::CONFIRMED, Basis::SALES);
    }
}
