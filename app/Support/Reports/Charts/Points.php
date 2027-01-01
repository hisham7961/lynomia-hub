<?php

namespace App\Support\Reports\Charts;

use App\Support\Money\ShortAmount;

/**
 * **رقمان لكلِّ شيء، نقطةٌ حيث يلتقيان**: كم بيع من الصنف، وكم بقي منه. فالكثيرُ بيعُه القليلُ ما يبقى منه يُرى في زاويته.
 *
 * ما نقص أحدُ رقميه ليس في الرسم، ويُسمّى تحته بسببه: تكلفةٌ لا تُعرف (`unknown`) غيرُ تكلفةٍ معلومةٍ بلا مبيعٍ تُنسب إليه (`unsold`). وما تحت الصفر مربّعٌ لا دائرة: الشكلُ يقول ما يقوله اللون. وهامشٌ دون −100٪ يُسمّى
 * ولا يُرسم، كي لا يُضغط الباقي كلُّه في سطر.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/charts/Points.vue
 */
final class Points
{
    private const NAMED = 7;
    private const FLOOR = -100.0;
    /** عرضُ الرسم وطولُه بالتقريب، لمواضع الأسماء وحدَها */
    private const SIZES = ['wide' => [980, 320], 'slim' => [300, 320]];

    /**
     * @param  list<array{key: string, name: string, revenue: string, pct: ?string, margin: ?string, loss: bool}>  $items
     * @return array{marks: list<array<string, mixed>>, unknown: list<array<string, mixed>>, unsold: list<array<string, mixed>>, off: list<array<string, mixed>>, across: list<array{at: float, text: string}>, up: list<array{at: float, text: string}>, zero: float}|null
     */
    public static function of(array $items): ?array
    {
        $unknown = array_values(array_filter($items, fn (array $x) => $x['margin'] === null));
        $unsold = array_values(array_filter($items, fn (array $x) => $x['margin'] !== null && $x['pct'] === null));
        $off = array_values(array_filter($items, fn (array $x) => $x['pct'] !== null && (float) $x['pct'] < self::FLOOR));
        $in = array_values(array_filter($items, fn (array $x) => $x['pct'] !== null && (float) $x['pct'] >= self::FLOOR));
        if (count($in) < 3) return null;   // نقطتان جملةٌ لا رسم
        [$across, $right] = self::axis(0.0, max(array_map(fn (array $x) => (float) $x['revenue'], $in)), 4, fn (string $v) => ShortAmount::tick($v));
        $pct = array_map(fn (array $x) => (float) $x['pct'], $in);
        [$up, $top, $foot] = self::axis(min(0.0, ...$pct), max(0.0, ...$pct), 4, fn (string $v) => "\u{2066}" . ShortAmount::tick($v) . "%\u{2069}");
        $y = fn (float $v) => round(100 - ($v - $foot) * 100 / ($top - $foot), 2);
        $marks = array_map(fn (array $x) => ['x' => round((float) $x['revenue'] * 100 / $right, 2), 'y' => $y((float) $x['pct'])] + $x, $in);
        foreach (self::SIZES as $k => $size) foreach (self::names($marks, ...$size) as $i => $side) $marks[$i][$k] = $side;

        return ['marks' => $marks, 'unknown' => $unknown, 'unsold' => $unsold, 'off' => $off, 'across' => $across, 'up' => array_map(fn (array $t) => ['at' => 100 - $t['at']] + $t, $up), 'zero' => $y(0.0)];
    }

    /** @param callable(string): string $say @return array{0: list<array{at: float, text: string}>, 1: float, 2: float} العلاماتُ وأعلى المحور وأدناه */
    private static function axis(float $low, float $high, int $n, callable $say): array
    {
        if ($high - $low <= 0.0) $high = $low + 1.0;
        $raw = ($high - $low) / $n;
        $p = 10 ** floor(log10($raw));
        $step = 10 * $p;
        foreach ([1, 2, 5] as $k) if ($raw <= $k * $p) {
            $step = $k * $p;
            break;
        }
        [$from, $to] = [(int) floor($low / $step), (int) ceil($high / $step)];
        $ticks = [];
        for ($i = $from; $i <= $to; $i++) $ticks[] = ['at' => round(($i - $from) * 100 / ($to - $from), 2), 'text' => $say(number_format($i * $step, max(0, (int) -floor(log10($step))), '.', ''))];

        return [$ticks, $to * $step, $from * $step];
    }

    /** أسماءُ الأكثر مبيعاً بجانب نقاطها، حيث لا يغطّي الاسمُ نقطةً ولا اسماً @param list<array<string, mixed>> $marks @return array<int, string> الموضعُ ⇒ الجهة */
    private static function names(array $marks, int $wide, int $tall): array
    {
        $box = fn (array $m, float $w) => ['x' => $m['x'] * $wide / 100, 'y' => $m['y'] * $tall / 100, 'w' => $w];
        $taken = array_map(fn (array $m) => [$m['x'] * $wide / 100 - 7, $m['y'] * $tall / 100 - 7, 14.0, 14.0], $marks);
        $hits = function (array $b, int $own) use (&$taken): bool {
            foreach ($taken as $i => $t) if ($i !== $own && $b[0] < $t[0] + $t[2] && $b[0] + $b[2] > $t[0] && $b[1] < $t[1] + $t[3] && $b[1] + $b[3] > $t[1]) return true;

            return false;
        };
        $out = [];
        foreach (array_slice($marks, 0, self::NAMED, true) as $i => $m) {
            $b = $box($m, mb_strlen((string) $m['name']) * 7.4 + 8);
            foreach (['after' => $b['x'] + 9, 'before' => $b['x'] - 9 - $b['w']] as $side => $x) {
                $at = [$x, $b['y'] - 11, $b['w'], 22.0];
                if ($x < 0 || $x + $b['w'] > $wide || $hits($at, $i)) continue;
                $taken["n{$i}"] = $at;
                $out[$i] = $side;
                break;
            }
        }

        return $out;
    }
}
