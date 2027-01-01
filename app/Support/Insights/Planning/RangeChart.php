<?php

namespace App\Support\Insights\Planning;

use App\Support\Money\ShortAmount;

/**
 * هندسةُ رسم المدى: ما حصل متّصل، وما نتوقعه متقطّع، ومداه مظلَّل، وخطٌّ يُقاس عليه (موازنةٌ أو حدّ). الزمنُ من اليمين كما تُقرأ الصفحة.
 * الأعدادُ هنا مواضعُ على الشاشة لا مبالغ؛ والمبالغُ نصوصُها كما جاءت.
 */
final class RangeChart
{
    public const W = 1000;
    public const H = 300;

    /**
     * @param  list<array{label: string, at?: string, actual?: ?string, expected?: ?string, low?: ?string, high?: ?string, line?: ?string}>  $points  بترتيب الزمن، و`at` يومُها إن لم تتساوَ المسافاتُ بينها
     * @return array{actual: list<string>, expected: list<string>, range: ?string, line: list<string>, ticks: list<array{y: float, text: string}>, labels: list<array{x: float, text: string}>, zero: ?float}|null
     */
    public static function of(array $points): ?array
    {
        $values = [];
        foreach ($points as $p) foreach (['actual', 'expected', 'low', 'high', 'line'] as $k) if (isset($p[$k])) $values[] = (float) $p[$k];
        $n = count($points);
        if ($n < 2 || $values === []) return null;
        [$min, $max] = [min(0.0, ...$values), max(0.0, ...$values)];
        if ($max - $min <= 0.0) $max = 1.0;
        $step = self::step(($max - $min) / 3);
        [$min, $max] = [floor($min / $step) * $step, ceil($max / $step) * $step];
        $when = array_map(fn (array $p, int $i) => isset($p['at']) ? intdiv((int) strtotime($p['at'] . ' UTC'), 86400) : $i, $points, array_keys($points));
        $part = fn (int $i) => ($when[$i] - $when[0]) / max(1, $when[$n - 1] - $when[0]);
        $x = fn (int $i) => round(self::W * (1 - $part($i)), 1);
        $y = fn (string $v) => round(self::H - ((float) $v - $min) * self::H / ($max - $min), 1);

        $paths = fn (string $k) => self::runs(array_map(fn (array $p, int $i) => isset($p[$k]) ? $x($i) . ',' . $y($p[$k]) : null, $points, array_keys($points)));
        $band = [];
        foreach ($points as $i => $p) if (isset($p['low'], $p['high'])) $band[$i] = $p;
        $range = count($band) < 2 ? null : implode(' ', [...array_map(fn (int $i) => $x($i) . ',' . $y((string) $points[$i]['high']), array_keys($band)), ...array_map(fn (int $i) => $x($i) . ',' . $y((string) $points[$i]['low']), array_reverse(array_keys($band)))]);
        $ticks = [];
        for ($v = $min; $v <= $max + $step / 2; $v += $step) $ticks[] = ['y' => round(100 - ($v - $min) * 100 / ($max - $min), 2), 'text' => ShortAmount::tick(number_format($v, max(0, (int) -floor(log10($step))), '.', ''))];
        // أوّلُ الرسم وآخرُه وحيث ينتهي ما حصل: ثلاثُ علاماتٍ لا تتراكب على شاشةٍ ضيّقة
        $now = array_key_last(array_filter($points, fn (array $p) => isset($p['actual'])));
        $at = [];
        foreach ([0, $now, $n - 1] as $i) if ($i !== null && ($i === 0 || $i === $n - 1 || ($part($i) > 0.25 && $part($i) < 0.75))) $at[$i] = ['x' => round($part($i) * 100, 2), 'text' => $points[$i]['label']];
        $at = array_values($at);

        return ['actual' => $paths('actual'), 'expected' => $paths('expected'), 'range' => $range, 'line' => $paths('line'), 'ticks' => $ticks, 'labels' => $at, 'zero' => $min < 0 ? $y('0') : null];
    }

    /** خطوطٌ متّصلة، وما بينها فراغٌ حيث لا رقم @param list<string|null> $dots @return list<string> */
    private static function runs(array $dots): array
    {
        $out = [];
        $run = [];
        foreach ([...$dots, null] as $d) {
            if ($d !== null) {
                $run[] = $d;
                continue;
            }
            if (count($run) > 1) $out[] = implode(' ', $run);
            $run = [];
        }

        return $out;
    }

    /** أقربُ خطوةٍ مستديرة: 1 أو 2 أو 5 في قوّةٍ من عشرة */
    private static function step(float $raw): float
    {
        $p = 10 ** floor(log10($raw));
        foreach ([1, 2, 5, 10] as $k) if ($raw <= $k * $p) return $k * $p;

        return 10 * $p;
    }
}
