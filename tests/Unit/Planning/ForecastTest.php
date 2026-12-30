<?php

namespace Tests\Unit\Planning;

use App\Support\Metrics\Planning\Forecast;
use App\Support\Metrics\Planning\History;
use App\Support\Metrics\Planning\Methods;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** سلاسلُ مصنوعةٌ تعرف جوابَها، وحسابٌ ثانٍ كُتب من التعريف لا من المحرّك */
class ForecastTest extends TestCase
{
    private const SEASON = [40, -10, -25, 5, 0, -30, -40, 10, 15, 20, 5, 10];

    /** كلُّ شهرٍ على يومين: العاشرُ (40%) والعشرون (60%) @param list<int|float> $totals */
    private static function history(array $totals, int $day = 0, ?float $current = null, string $first = '2023-01'): History
    {
        $days = [];
        $m = CarbonImmutable::parse($first . '-01', 'UTC');
        foreach ([...$totals, ...($day > 0 ? [$current ?? 0] : [])] as $t) {
            $days[$m->setDay(10)->toDateString()] = BigDecimal::of((string) $t)->multipliedBy('0.4');
            $days[$m->setDay(20)->toDateString()] = BigDecimal::of((string) $t)->multipliedBy('0.6');
            $m = $m->addMonth();
        }
        $asOf = $day > 0 ? $m->subMonth()->setDay($day) : $m->subDay();

        return History::of(array_filter($days, fn ($d) => $d <= $asOf->toDateString(), ARRAY_FILTER_USE_KEY), $first . '-01', $asOf->toDateString());
    }

    /** @return list<float> */
    private static function values(array $r): array
    {
        return array_map(fn ($m) => round((float) (string) $m['value'], 3), $r['months']);
    }

    public function test_a_repeating_year_is_repeated_and_carries_no_range_wider_than_its_errors(): void
    {
        $y = [];
        for ($i = 0; $i < 30; $i++) $y[] = 1000 + 10 * self::SEASON[$i % 12];
        $r = Forecast::of(self::history($y), 3);

        $this->assertSame(Methods::LAST_YEAR, $r['method'], 'التساوي للأبسط');
        $this->assertSame([600.0, 1100.0, 1150.0], self::values($r));   // يوليو وأغسطس وسبتمبر
        $this->assertTrue($r['months'][0]['low']->isEqualTo(600) && $r['months'][0]['high']->isEqualTo(600));
        $this->assertSame(['0.0', '0.0', false], [$r['error']['ours'], $r['error']['last_year'], $r['error']['better']]);
    }

    public function test_a_straight_line_is_found_and_beats_last_year(): void
    {
        $r = Forecast::of(self::history(array_map(fn ($i) => 500 + 20 * $i, range(0, 29))), 4);

        $this->assertSame([1100.0, 1120.0, 1140.0, 1160.0], self::values($r));
        $this->assertSame(Methods::TREND, $r['method']);
        $this->assertTrue($r['error']['better']);
        $this->assertTrue($r['months'][3]['sum']->isEqualTo(1100 + 1120 + 1140 + 1160));
    }

    public function test_growth_with_a_season_is_recovered_exactly(): void
    {
        $y = array_map(fn ($i) => 2000 + 15 * $i + 10 * self::SEASON[$i % 12], range(0, 35));
        $r = Forecast::of(self::history($y), 12);

        $this->assertSame(Methods::SEASONAL, $r['method']);
        foreach (self::values($r) as $h => $v) $this->assertEqualsWithDelta(2000 + 15 * (36 + $h) + 10 * self::SEASON[$h], $v, 0.01, "الشهر {$h}");
    }

    public function test_the_current_month_adds_what_usually_remains_to_what_already_happened(): void
    {
        // حتى يوم 15 يُباع 40% عادةً، وبيع هذا الشهرَ 500: فالمتوقَّع 500 + 60% من توقع الشهر (1000)
        $r = Forecast::of(self::history(array_fill(0, 20, 1000), 15, 1250), 2);

        $this->assertSame([1100.0, 1000.0], self::values($r));
        $this->assertTrue($r['months'][0]['low']->isGreaterThanOrEqualTo(500), 'لا ينزل المدى عمّا حصل');
    }

    public function test_fifteen_months_are_not_enough_and_a_partial_first_month_does_not_count(): void
    {
        $this->assertSame('too_short', Forecast::of(self::history(array_fill(0, 15, 100)), 3)['state']);
        $this->assertSame('ok', Forecast::of(self::history(array_fill(0, 16, 100)), 3)['state']);

        $h = History::of(['2023-01-05' => BigDecimal::of(5), '2023-02-01' => BigDecimal::of(7)], '2023-01-05', '2023-03-31');
        $this->assertSame(['2023-02', '2023-03'], $h->months);
        $this->assertTrue($h->values[1]->isZero(), 'شهرٌ بلا بيعٍ بعد البداية صفرٌ حقيقيّ');
        // شهورٌ خاليةٌ قبل أوّل بيعٍ ليست تاريخاً
        $this->assertSame(['2023-04'], History::of(['2023-04-09' => BigDecimal::of(7)], '2020-01-01', '2023-04-30')->months);
        // وشهرٌ ينقصه سعرُ صرفٍ يقطع ما قبله
        $this->assertSame(['2023-03'], History::of(['2023-01-05' => BigDecimal::of(5), '2023-02-01' => null, '2023-03-01' => BigDecimal::of(3)], '2023-01-01', '2023-03-31')->months);
    }

    public function test_a_step_measured_fewer_than_four_times_has_no_range(): void
    {
        $r = Forecast::of(self::history(array_map(fn ($i) => 100 + $i % 5, range(0, 15))), 4);

        $this->assertSame([4, 3, 2, 1], array_column($r['months'], 'tries'));
        $this->assertNotNull($r['months'][0]['high']);
        $this->assertNull($r['months'][1]['high'], 'ثلاثُ مرّاتٍ لا تكفي لمدى');
        $this->assertNull($r['months'][3]['sum_high']);
    }

    /** ما بعد نقطة التوقع لا يصل إليها: نُفسد المستقبلَ كلَّه فلا يتبدّل قولٌ سابقٌ ولا اختيارُه */
    public function test_the_future_never_reaches_a_past_forecast(): void
    {
        $y = self::noisy(36);
        $before = Forecast::of(self::history($y), 6)['trials'];
        $checked = 0;
        foreach ([18, 24, 30] as $cut) {
            $spoiled = $y;
            for ($i = $cut; $i < 36; $i++) $spoiled[$i] = 90000 - 137 * $i * ($i % 3);
            $h = self::history($spoiled);
            foreach (Forecast::of($h, 6)['trials'] as $i => $t) {
                if (array_search($t['from'], $h->months, true) >= $cut) continue;
                $this->assertSame([$before[$i]['from'], $before[$i]['step'], $before[$i]['method']], [$t['from'], $t['step'], $t['method']]);
                $this->assertTrue($before[$i]['said']->isEqualTo($t['said']), "قولُ {$t['from']} عن {$t['month']} تبدّل بما وقع بعده");
                $checked++;
            }
        }
        $this->assertGreaterThan(80, $checked);
    }

    /** الخطأُ المنشور والمدى والطريقة من حسابٍ ثانٍ بالأعداد العائمة كُتب من التعريف */
    public function test_the_published_error_choice_and_range_match_a_second_calculation(): void
    {
        foreach ([36, 29, 22, 17] as $n) {
            $y = self::noisy($n);
            $r = Forecast::of(self::history($y), 5);
            $g = self::second($y, 5);
            $this->assertSame($g['method'], $r['method'], "{$n} شهراً");
            $this->assertEqualsWithDelta($g['ours'], (float) $r['error']['ours'], 0.051);
            $this->assertEqualsWithDelta($g['year'], (float) $r['error']['last_year'], 0.051);
            foreach ($r['months'] as $k => $m) {
                $this->assertEqualsWithDelta($g['f'][$k], (float) (string) $m['value'], 0.01);
                $g['w'][$k] === null ? $this->assertNull($m['high']) : $this->assertEqualsWithDelta($g['f'][$k] + $g['w'][$k], (float) (string) $m['high'], 0.01);
            }
        }
    }

    /** @return list<int> */
    private static function noisy(int $n): array
    {
        return array_map(fn (int $i) => 3000 + 25 * $i + 12 * self::SEASON[$i % 12] + (($i * 7919 + 104729) % 613) - 300, range(0, $n - 1));
    }

    /** @param list<int> $y @return array<string, mixed> */
    private static function second(array $y, int $steps): array
    {
        $f = [
            'last_year' => fn (array $p, int $h) => $p[count($p) - 12 + (($h - 1) % 12)],
            'average' => fn (array $p, int $h) => array_sum(array_slice($p, -3)) / 3,
            'smoothed' => fn (array $p, int $h) => array_reduce(array_slice($p, 1), fn ($l, $v) => 0.3 * $v + 0.7 * $l, $p[0]),
            'trend' => function (array $p, int $h) {
                $n = count($p); $mx = ($n - 1) / 2; $my = array_sum($p) / $n; $a = $b = 0.0;
                foreach ($p as $i => $v) { $a += ($i - $mx) * ($v - $my); $b += ($i - $mx) ** 2; }

                return $my + $a / $b * ($n - 1 + $h - $mx);
            },
        ];
        $f['seasonal'] = function (array $p, int $h) use ($f) {
            $n = count($p);
            if ($n < 24) return null;
            $g = [];
            for ($i = 6; $i < $n - 6; $i++) $g[$i % 12][] = $p[$i] - (array_sum(array_slice($p, $i - 5, 11)) + ($p[$i - 6] + $p[$i + 6]) / 2) / 12;
            $o = array_map(fn ($x) => array_sum($x) / count($x), $g);
            $mean = array_sum($o) / 12;
            $flat = [];
            foreach ($p as $i => $v) $flat[] = $v - ($o[$i % 12] - $mean);

            return $f['trend']($flat, $h) + $o[($n - 1 + $h) % 12] - $mean;
        };
        $say = function (string $m, int $upTo, int $h) use ($y, $f) {
            $v = $f[$m](array_slice($y, 0, $upTo), $h);

            return $v === null ? null : max(0, $v);
        };
        $choose = function (int $upTo) use ($y, $say) {   // ما وقع حتى الشهر رقم $upTo
            $best = 'last_year'; $low = 1.0;
            foreach (['average', 'smoothed', 'trend', 'seasonal'] as $m) {
                $a = $b = 0.0; $n = 0;
                for ($o = 12; $o < $upTo; $o++) for ($h = 1; $h <= 3 && $o + $h <= $upTo; $h++) {
                    if (($v = $say($m, $o, $h)) === null) continue;
                    $a += abs($v - $y[$o + $h - 1]); $b += abs($say('last_year', $o, $h) - $y[$o + $h - 1]); $n++;
                }
                if ($n >= 6 && $a / $b < $low - 1e-9) { $low = $a / $b; $best = $m; }
            }

            return $best;
        };
        $all = count($y);
        $e = []; $ours = $year = $size = 0.0;
        for ($o = 12; $o < $all; $o++) {
            $m = $choose($o);
            for ($h = 1; $h <= $steps && $o + $h <= $all; $h++) {
                $was = $y[$o + $h - 1];
                $e[$h][] = abs($say($m, $o, $h) - $was);
                if ($h <= 3) { $ours += abs($say($m, $o, $h) - $was); $year += abs($say('last_year', $o, $h) - $was); $size += $was; }
            }
        }
        $m = $choose($all);
        $w = []; $wide = 0.0;
        for ($h = 1; $h <= $steps; $h++) {
            $x = $e[$h] ?? []; sort($x); $n = count($x);
            $w[] = $n < 4 ? null : ($wide = max($wide, $x[min($n, (int) ceil(0.8 * ($n + 1) - 1e-9)) - 1]));
        }

        return ['method' => $m, 'ours' => round($ours / $size * 100, 1), 'year' => round($year / $size * 100, 1), 'f' => array_map(fn ($h) => $say($m, $all, $h), range(1, $steps)), 'w' => $w];
    }
}
