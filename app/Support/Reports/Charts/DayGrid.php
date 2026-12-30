<?php

namespace App\Support\Reports\Charts;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * **كلُّ يومٍ من فترةٍ مربّعاً**: الأسابيعُ أعمدة وأيّامُ الأسبوع صفوف. يقول ما لا يقوله خطّ: أيُّ أيّام الأسبوع يحمل البيع.
 *
 * ويومٌ بلا بياناتٍ غيرُ يومِ صفر: المجهولُ مخطَّطٌ، والصفرُ مربّعٌ فارغ. والدرجاتُ خمسٌ تُقطع عند أخماس ما في الفترة نفسِها،
 * فيومٌ عظيمٌ واحدٌ لا يحشر بقيّةَ الأيّام في أفتح درجة.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/charts/heat.js (`stepsOf` · `weeksOf` · `filled`) وWeekShares.vue
 */
final class DayGrid
{
    public const STEPS = 5;

    /** الأحدُ أوّلُ الأسبوع */
    public const WEEKDAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    private const MONTHS = [1 => 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    private const LONGEST = 400;

    /**
     * @param  array<string, BigDecimal|string|null>  $days  «2026-12-01» ⇒ مبلغُه. واليومُ الغائبُ عنها مجهولٌ كالذي قيمتُه null
     * @return array{weeks: list<array{month: ?string, days: list<array{day: string, value: ?string, look: string, step: int}|null>}>, weekdays: list<array{name: string, average: ?string, known: int, width: string}>, best: ?int, known: int, unknown: int, zero: int, under: int}
     */
    public static function of(array $days, string $from, string $to): array
    {
        [$first, $last] = [CarbonImmutable::parse($from, 'UTC')->startOfDay(), CarbonImmutable::parse($to, 'UTC')->startOfDay()];
        if ($last->lessThan($first) || $first->diffInDays($last) >= self::LONGEST) throw new \InvalidArgumentException('فترةُ التقويم مقلوبةٌ أو أطولُ من ' . self::LONGEST . ' يوم');

        $all = [];
        for ($d = $first; $d->lessThanOrEqualTo($last); $d = $d->addDay()) {
            $v = $days[$key = $d->toDateString()] ?? null;
            $all[$key] = $v === null ? null : BigDecimal::of($v);
        }
        $step = self::steps(array_filter($all));

        $weeks = $column = [];
        $month = null;
        $sums = array_fill(0, 7, [BigDecimal::zero(), 0]);
        $count = ['known' => 0, 'unknown' => 0, 'zero' => 0, 'under' => 0];
        for ($i = 0; $i < $first->dayOfWeek; $i++) $column[] = null;
        foreach ($all as $key => $v) {
            $weekday = count($column);
            $column[] = ['day' => $key, 'value' => $v === null ? null : (string) $v] + $step($v);
            $count[$v === null ? 'unknown' : 'known']++;
            if ($v !== null) {
                $sums[$weekday] = [$sums[$weekday][0]->plus($v), $sums[$weekday][1] + 1];
                if (! $v->isPositive()) $count[$v->isZero() ? 'zero' : 'under']++;
            }
            if ($weekday === 6 || $key === $last->toDateString()) {
                $weeks[] = ['month' => null, 'days' => array_pad($column, 7, null)];
                $column = [];
            }
        }
        foreach ($weeks as $i => $w) {
            // اسمُ الشهر على أوّل أسبوعٍ فيه، ولا يُكتب على ذيلِ شهرٍ سبق الفترة: يتداخل مع الذي بعده
            $at = CarbonImmutable::parse(array_values(array_filter($w['days']))[0]['day'], 'UTC')->month;
            if ($at === $month) continue;
            $next = isset($weeks[$i + 2]) ? CarbonImmutable::parse($weeks[$i + 2]['days'][0]['day'] ?? $weeks[$i + 1]['days'][0]['day'], 'UTC')->month : $at;
            if ($month !== null || $next === $at) $weeks[$i]['month'] = self::MONTHS[$at];
            $month = $at;
        }

        return ['weeks' => $weeks, ...self::weekdays($sums), ...$count];
    }

    /** ما يُباع في اليوم الواحد من كلِّ يوم أسبوع: متوسطُ ما عُرف منها، فأسبوعٌ ناقصٌ لا يظلم يومَه @param list<array{0: BigDecimal, 1: int}> $sums @return array{weekdays: list<array{name: string, average: ?string, known: int, width: string}>, best: ?int} */
    private static function weekdays(array $sums): array
    {
        $average = array_map(fn (array $s) => $s[1] === 0 ? null : $s[0]->dividedBy($s[1], 6, RoundingMode::HalfUp), $sums);
        $best = null;
        foreach ($average as $i => $a) if ($a !== null && $a->isPositive() && ($best === null || $a->isGreaterThan($average[$best]))) $best = $i;
        $top = $best === null ? null : $average[$best];

        return ['weekdays' => array_map(fn (int $i) => ['name' => self::WEEKDAYS[$i], 'average' => $average[$i] === null ? null : (string) $average[$i], 'known' => $sums[$i][1],
            'width' => $top === null || $average[$i] === null || ! $average[$i]->isPositive() ? '0' : (string) $average[$i]->multipliedBy(100)->dividedBy($top, 2, RoundingMode::HalfUp)], range(0, 6)), 'best' => $best];
    }

    /** @param array<string, BigDecimal> $values @return \Closure(?BigDecimal): array{look: string, step: int} */
    private static function steps(array $values): \Closure
    {
        $sizes = array_values(array_map(fn (BigDecimal $v) => $v->abs(), array_filter($values, fn (BigDecimal $v) => ! $v->isZero())));
        usort($sizes, fn (BigDecimal $a, BigDecimal $b) => $a->compareTo($b));
        $n = count($sizes);
        $cuts = $n === 0 ? [] : array_map(fn (int $k) => $sizes[min($n - 1, intdiv($k * $n, self::STEPS))], range(1, self::STEPS - 1));

        return fn (?BigDecimal $v) => match (true) {
            $v === null => ['look' => 'unknown', 'step' => 0],
            $v->isZero() => ['look' => 'none', 'step' => 0],
            default => ['look' => $v->isPositive() ? 'over' : 'under', 'step' => 1 + count(array_filter($cuts, fn (BigDecimal $c) => $v->abs()->isGreaterThan($c)))],
        };
    }
}
