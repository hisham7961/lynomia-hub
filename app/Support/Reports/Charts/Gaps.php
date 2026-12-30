<?php

namespace App\Support\Reports\Charts;

use Carbon\CarbonInterface;

/**
 * **يومٌ لم يُقَس لا يُطوى** (F-008): لقطاتٌ يوميّةٌ، أو كلَّ بضعةِ أيّامٍ بخطوةٍ واحدة، تُردّ إليها المواضعُ الناقصةُ وقيمتُها null،
 * فينقطع الخطُّ عندها بدل أن يصل ما قبلها بما بعدها. وما لا خطوةَ واحدةً له يُترك كما هو.
 */
final class Gaps
{
    private const LONGEST = 120;

    /**
     * @param  list<array{at: mixed, value: float|int|string|null}>  $points  بترتيب الزمن
     * @return list<array{at: mixed, value: float|int|string|null}>
     */
    public static function fill(array $points): array
    {
        $steps = [];
        foreach ($points as $i => $p) {
            if (! $p['at'] instanceof CarbonInterface || $p['at']->format('His') !== '000000') return $points;
            if ($i > 0) $steps[] = (int) round($points[$i - 1]['at']->diffInDays($p['at']));
        }
        $step = $steps === [] ? 0 : min($steps);
        if ($step < 1 || max($steps) === $step || intdiv(array_sum($steps), $step) >= self::LONGEST) return $points;

        $out = [$points[0]];
        foreach ($steps as $i => $gap) {
            if ($gap % $step !== 0) return $points;
            for ($d = $step; $d < $gap; $d += $step) $out[] = ['at' => $points[$i]['at']->copy()->addDays($d), 'value' => null];
            $out[] = $points[$i + 1];
        }

        return $out;
    }
}
