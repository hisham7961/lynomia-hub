<?php

namespace App\Support\Reports\Charts;

/**
 * **نهرُ المال: من أين جاء وأين ذهب.** الروافدُ تجتمع في مجرى، وما يخرج منه فروعٌ، وما بقي في أعلاه. الكلُّ بمقياسٍ واحد:
 * سُمكُ كلِّ ماءٍ بقدر ما يحمل. الهندسةُ وحدَها هنا (بكسلٌ عموديّاً ومئويّةٌ أفقيّاً من بداية السطر)، والمبالغُ محسوبةٌ قبلها.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/current/river.js (`riverOf`)
 */
final class River
{
    private const GAP = 8.0;
    private const PITCH = 58.0;   // أقلُّ ما يسع اسماً في سطرين ومبلغَه
    private const JOIN = 38.0;
    private const PART = 52.0;
    private const UNKNOWN = 9.0;  // سُمكُ المتقطّع: ليس مقداراً

    /**
     * @param  list<array<string, mixed>>  $sources  `value` موجبٌ دائماً
     * @param  list<array<string, mixed>>  $branches  الباقي أوّلاً، و`value` = null لما لا يُعرف
     * @return array{height: int, trunk: array{y: float, h: float}, sources: list<array<string, mixed>>, branches: list<array<string, mixed>>}|null
     */
    public static function draw(array $sources, array $branches): ?array
    {
        $size = fn (array $x) => max(0.0, (float) ($x['value'] ?? 0));   // للرسم وحدَه
        $whole = array_sum(array_map($size, $sources));
        if ($whole <= 0) return null;
        $height = max(230.0, max(count($sources), count($branches)) * (self::PITCH + 8));
        $stack = fn (array $rows, float $k) => array_sum(array_map(fn (array $x) => max($size($x) * $k + self::GAP, self::PITCH), $rows));
        [$low, $high] = [0.0, $height / $whole];
        for ($i = 0; $i < 40; $i++) {
            $k = ($low + $high) / 2;
            max($stack($sources, $k), $stack($branches, $k)) > $height ? $high = $k : $low = $k;
        }
        $k = $low;
        $top = ($height - $whole * $k) / 2;
        $lay = function (array $rows, bool $in) use ($size, $k, $height, $stack, $top) {
            $y = ($height - $stack($rows, $k)) / 2;
            $port = $top;
            $out = [];
            foreach ($rows as $x) {
                $flow = $size($x) * $k;
                // أقلُّ السُمك لمبلغٍ قليل، والصفرُ لا ماءَ له
                $thick = $x['value'] === null ? self::UNKNOWN : ($flow > 0 ? max($flow, 1.5) : 0.0);
                $room = max($flow + self::GAP, self::PITCH);
                $at = $y + ($room - $thick) / 2;
                $onTrunk = $x['value'] === null ? self::UNKNOWN : ($flow > 0 ? max($flow, 1.0) : 0.0);
                $from = $x['value'] === null ? $port - self::UNKNOWN : $port;
                $out[] = ['mid' => round($y + $room / 2, 1), 'd' => $in ? self::ribbon(0, $at, $thick, self::JOIN, $from, $onTrunk) : self::ribbon(self::PART, $from, $onTrunk, 100, $at, $thick)] + $x;
                $y += $room;
                $port += $flow;
            }

            return $out;
        };

        return ['height' => (int) ceil($height), 'trunk' => ['y' => round($top, 1), 'h' => round($whole * $k, 1)], 'sources' => $lay($sources, true), 'branches' => $lay($branches, false)];
    }

    private static function ribbon(float $xa, float $ya, float $ta, float $xb, float $yb, float $tb): string
    {
        $m = ($xa + $xb) / 2;

        return sprintf('M%.1F %.1FC%.1F %.1F %.1F %.1F %.1F %.1FV%.1FC%.1F %.1F %.1F %.1F %.1F %.1FZ', $xa, $ya, $m, $ya, $m, $yb, $xb, $yb, $yb + $tb, $m, $yb + $tb, $m, $ya + $ta, $xa, $ya + $ta);
    }
}
