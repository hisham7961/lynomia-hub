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

    /**
     * الخطأُ المنشور والمدى والطريقة من حسابٍ ثانٍ بالأعداد العائمة كُتب من التعريف.
     *
     * تبدّل التعريفُ فتبدّل هذا الحسابُ معه (مراجعةُ الدفعة 4: مدى شركةٍ تنمو 5% كلَّ شهرٍ لم يسع عامَها التالي ولا مرّةً من مئة): أُضيفت طريقةُ
     * «العام الماضي مع النموّ»، والطرقُ تُقارَن على الشهور نفسِها، والخطأُ القديمُ يُكبَّر بحجم الشركة اليوم، والمدى يُمدّ بعد تبدّلٍ لم يُعتد.
     */
    public function test_the_published_error_choice_and_range_match_a_second_calculation(): void
    {
        $seen = [];
        $half = fn (array $y, int $ago) => array_map(fn (int $i) => $i >= count($y) - $ago ? intdiv($y[$i], 2) : $y[$i], array_keys($y));
        $series = [self::noisy(36), self::noisy(29), self::noisy(22), self::noisy(17), $half(self::noisy(36), 1), $half(self::noisy(34), 3),
            array_map(fn (int $i) => (int) round(900 * 1.03 ** $i) + ($i * 7919) % 97, range(0, 35)), array_map(fn (int $i) => 4000 - 60 * $i + ($i * 7919) % 211, range(0, 32))];
        foreach ($series as $no => $y) {
            $r = Forecast::of(self::history($y), 5);
            $g = self::second($y, 5);
            $this->assertSame($g['method'], $r['method'], "السلسلة {$no}");
            $this->assertEqualsWithDelta($g['ours'], (float) $r['error']['ours'], 0.051);
            $this->assertEqualsWithDelta($g['year'], (float) $r['error']['last_year'], 0.051);
            $this->assertSame([$g['turn'][0] ?? null, $g['lean']], [$r['turn']['months'] ?? null, $r['lean']], "السلسلة {$no}");
            if ($g['turn'] !== null) $this->assertEqualsWithDelta($g['turn'][1], (float) (string) $r['turn']['off'], 0.01);
            foreach ($r['months'] as $k => $m) foreach (['value', 'low', 'high', 'sum', 'sum_low', 'sum_high'] as $what) {
                $g[$what][$k] === null ? $this->assertNull($m[$what]) : $this->assertEqualsWithDelta($g[$what][$k], (float) (string) $m[$what], 0.02, "السلسلة {$no}، {$what} بعد {$k}");
            }
            $seen[] = $r['method'] . ($r['turn'] === null ? '' : ' تبدّل') . ($r['lean'] === null ? '' : ' يميل');
        }
        $this->assertContains(Methods::GROWTH, $seen, 'لم تُجرَّب طريقةُ النموّ');
        $this->assertNotEmpty(array_filter($seen, fn (string $x) => str_contains($x, 'تبدّل')), 'لم يُجرَّب المدُّ بعد التبدّل');
    }

    public function test_steady_growth_is_followed_and_a_jump_is_not_called_growth(): void
    {
        $grows = fn (int $i) => 1000 * 1.03 ** $i;
        $r = Forecast::of(self::history(array_map(fn (int $i) => round($grows($i), 3), range(0, 35))), 12);
        $this->assertSame(Methods::GROWTH, $r['method']);
        foreach (self::values($r) as $k => $v) $this->assertEqualsWithDelta($grows(36 + $k), $v, 0.05);

        // خمسةُ أضعافٍ منذ 11 شهراً: من قبل القفزة شهرٌ واحد، وضربُ ما بعدها في خمسةٍ يعدّها مرّتين (25000 في الشهر)
        $r = Forecast::of(self::history([...array_fill(0, 13, 1000), ...array_fill(0, 11, 5000)]), 4);
        $this->assertSame([5000.0, 5000.0, 5000.0, 5000.0], array_slice(self::values($r), 0, 4));
        $this->assertNull(Methods::ahead(Methods::GROWTH, array_map(BigDecimal::of(...), [...array_fill(0, 13, 1000), ...array_fill(0, 11, 5000)]), 1), 'خمسةُ أضعافٍ قفزةٌ لا نموّ');
    }

    /** بيعت نصفُ ما اعتيد في آخر شهر: ما قبله لا يعرف ذلك، فالمدى يُمدّ إلى النصف ويُقال */
    public function test_what_just_changed_is_said_and_the_range_reaches_it(): void
    {
        $y = array_map(fn (int $i) => 1000 + ($i * 7919) % 61 - 30, range(0, 34));
        $before = Forecast::of(self::history($y), 4);
        $this->assertNull($before['turn']);
        $r = Forecast::of(self::history([...$y, 500]), 4);

        $this->assertSame(1, $r['turn']['months']);
        $this->assertEqualsWithDelta(500 - (float) (string) $before['months'][0]['value'], (float) (string) $r['turn']['off'], 0.01, 'ما وقع ناقص ما قيل قبله');
        $this->assertLessThanOrEqual(2000.0, (float) (string) $r['months'][3]['sum_low'], 'لو بقي النصفُ أربعةَ أشهر');
        $this->assertGreaterThan(3300.0, (float) (string) $r['months'][3]['sum'], 'والرقمُ نفسُه لا يتبدّل بشهرٍ واحد');
        // والمدى في الجهة الأخرى كما هو
        $this->assertLessThan(200.0, (float) (string) $r['months'][3]['sum_high']->minus($r['months'][3]['sum']));
    }

    /** نموٌّ بدأ منذ ثمانية أشهرٍ لا يسعه المدى، وكلُّ شهرٍ منها زاد على ما قيل: فيُقال */
    public function test_growth_that_began_lately_is_said_when_the_range_misses_it(): void
    {
        $y = array_map(fn (int $i) => (int) round(1000 * 1.05 ** max(0, $i - 27)) + ($i * 7919) % 41 - 20, range(0, 35));
        $r = Forecast::of(self::history($y), 12);

        $this->assertSame(true, $r['lean']['more'] ?? null);
        $this->assertGreaterThanOrEqual(5, $r['lean']['months']);
        $this->assertNull(Forecast::of(self::history(self::noisy(36)), 12)['lean'], 'ولا يُقال لمن أخطأنا فيه في الجهتين');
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
        $f['growth'] = function (array $p, int $h) use ($f) {
            if (count($p) < 15) return null;
            $by = array_sum(array_slice($p, -3)) / array_sum(array_slice($p, -15, 3));

            return $by > 3 || $by < 1 / 3 ? null : $by * $f['last_year']($p, $h);
        };
        $say = function (string $m, int $upTo, int $h) use ($y, $f) {
            $v = $f[$m](array_slice($y, 0, $upTo), $h);

            return $v === null ? null : max(0, $v);
        };
        $choose = function (int $upTo) use ($y, $say, $f) {   // ما وقع حتى الشهر رقم $upTo
            $best = 'last_year';
            foreach (array_keys($f) as $m) {
                if ($m === $best || $say($m, $upTo, 1) === null) continue;
                $a = $b = 0.0; $n = 0;
                for ($o = 12; $o < $upTo; $o++) for ($h = 1; $h <= 3 && $o + $h <= $upTo; $h++) {
                    if (($v = $say($m, $o, $h)) === null || ($w = $say($best, $o, $h)) === null) continue;
                    $a += abs($v - $y[$o + $h - 1]); $b += abs($w - $y[$o + $h - 1]); $n++;
                }
                if ($n >= 6 && $a < $b - 1e-6) $best = $m;
            }

            return $best;
        };
        $all = count($y);
        $size = fn (int $upTo) => array_sum(array_slice($y, $upTo - 12, 12)) / 12;
        $e = $es = $cum = []; $ours = $year = $whole = 0.0;
        for ($o = 12; $o < $all; $o++) {
            $m = $choose($o);
            $up = max(1, $size($all) / $size($o));
            $run = 0.0;
            for ($h = 1; $h <= max(3, $steps) && $o + $h <= $all; $h++) {
                $was = $y[$o + $h - 1];
                $run += $was - $say($m, $o, $h);
                $cum[$o][$h] = $run;
                if ($h <= $steps) { $e[$h][] = $up * abs($say($m, $o, $h) - $was); $es[$h][] = $up * abs($run); }
                if ($h <= 3) { $ours += abs($say($m, $o, $h) - $was); $year += abs($say('last_year', $o, $h) - $was); $whole += $was; }
            }
        }
        // أتبدّل الحال؟ آخرُ شهرٍ وآخرُ ثلاثة، بمرّةٍ ونصفٍ من أكبر ما سبق
        $turn = null; $each = 0.0;
        foreach ([1, 3] as $n) {
            if (! isset($cum[$all - $n])) continue;
            $x = array_filter(array_keys($cum), fn ($o) => $o + $n + 3 <= $all);
            $now = $cum[$all - $n][$n] * max(1, $size($all) / $size($all - $n));
            if (count($x) >= 4 && abs($now) > 1.5 * max(array_map(fn ($o) => abs($cum[$o][$n]) * max(1, $size($all) / $size($o)), $x)) && abs($now / $n) > abs($each) + 1e-9) [$turn, $each] = [[$n, $cum[$all - $n][$n]], $now / $n];
        }
        $signs = array_map(fn ($c) => $c[1] <=> 0.0, array_reverse(array_values($cum)));
        for ($n = 0; $n < count($signs) && $signs[$n] !== 0 && $signs[$n] === $signs[0]; $n++);

        $m = $choose($all);
        $out = ['method' => $m, 'ours' => round($ours / $whole * 100, 1), 'year' => round($year / $whole * 100, 1), 'turn' => $turn, 'lean' => $n < 5 ? null : ['months' => $n, 'more' => $signs[0] > 0]];
        $w = $ws = $sum = 0.0;
        $most = function (array $x, float $so): ?float {
            sort($x); $n = count($x);

            return $n < 4 ? null : max($so, $x[min($n, (int) ceil(0.8 * ($n + 1) - 1e-9)) - 1]);
        };
        for ($h = 1; $h <= $steps; $h++) {
            $sum += $v = $say($m, $all, $h);
            foreach ([['', $v, $most($e[$h] ?? [], $w), $each], ['sum_', $sum, $most($es[$h] ?? [], $ws), $each * $h]] as [$k, $at, $by, $moved]) {
                $out[$k . 'low'][] = $by === null ? null : max(0, $at - $by + min(0, $moved));
                $out[$k . 'high'][] = $by === null ? null : $at + $by + max(0, $moved);
                if ($by !== null) $k === '' ? $w = $by : $ws = $by;
            }
            $out['value'][] = $v; $out['sum'][] = $sum;
        }

        return $out;
    }
}
