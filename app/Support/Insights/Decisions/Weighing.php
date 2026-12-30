<?php

namespace App\Support\Insights\Decisions;

use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Board/Recommendation.php
 *
 * أيُّ الخيارات يتقدّم، ولماذا، وما الذي قد يقلب الترتيب. قواعدُ على ما كُتب وحدَه، بلا نموذج ذكاء.
 * ولا يُقال «يتقدّم» ما دام خيارٌ آخر مجهولٌ قد يسبقه.
 */
final class Weighing
{
    private const LEAST_LEAD = '5';

    private const HAS_TO_BE_KNOWN = ['law' => 'وضعه القانوني غير محسوم', 'money' => 'لا يُعرف ما يدرّه', 'cash' => 'لا يُعرف هل يغطيه النقد'];

    /**
     * @param  Collection<int, \App\Models\DecisionOption>  $options
     * @param  array<string, string>  $weights
     * @param  list<string>  $unbacked  خياراتٌ لا يسندها دليل
     * @return array{rows: array<string, array>, best: ?string, says: string, because: list<string>, sure: string}
     */
    public static function of(Collection $options, array $weights, string $least, ?string $available, array $unbacked = []): array
    {
        $weights = array_filter($weights, fn ($w) => BigDecimal::of($w)->isPositive());
        $rows = $totals = [];
        foreach ($options as $o) {
            $marks = Criteria::marks($o, $available);
            $blockers = Criteria::blockers($marks);
            $with = fn (?string $unknown) => Score::weigh($weights, $least,
                array_map(fn ($m) => $m['value'] ?? $unknown, array_intersect_key($marks, $weights)), $blockers);
            $score = $with(null);
            $rows[$o->id] = ['name' => $o->name, 'nothing' => $o->is_nothing, 'marks' => $marks, 'score' => $score->value,
                'coverage' => $score->coverage, 'low' => $with('0')->value, 'high' => $with('100')->value, 'blockers' => $blockers];
            if ($score->value !== null && ! $blockers) $totals[$o->id] = $score->value;
        }
        uasort($totals, fn ($a, $b) => BigDecimal::of($b)->compareTo($a));   // متساويان يبقيان بترتيب كتابتهما
        $best = array_key_first($totals);
        $none = fn (string $says) => ['rows' => $rows, 'best' => null, 'says' => $says, 'because' => [], 'sure' => Evidence::UNKNOWN];
        $names = fn (array $ids) => implode('، ', array_map(fn ($id) => '«' . $rows[$id]['name'] . '»', $ids));

        if (count($rows) < 2) return $none('اكتب خياراً واحداً على الأقل إلى جانب ترك الأمور كما هي.');
        if ($best === null) return $none('لا يتقدم خيار بعد: المعروف عنها كلها قليل، أو هناك ما يمنعها.');
        if ($dark = array_keys(array_filter($rows, fn ($r) => $r['score'] === null && ! $r['blockers']))) {
            return $none('لا يتقدم خيار بعد: المعروف قليل عن ' . $names($dark) . '.');
        }

        $open = fn (string $id) => array_intersect_key(self::HAS_TO_BE_KNOWN, array_filter($rows[$id]['marks'], fn ($m) => $m['value'] === null), $weights);
        if ($lacks = $open($best)) return $none($names([$best]) . ' في المقدمة، لكن ' . implode('، و', $lacks) . '.');

        $may = array_values(array_filter(array_keys($totals),
            fn ($id) => $id !== $best && BigDecimal::of($rows[$id]['high'])->isGreaterThanOrEqualTo($rows[$best]['low'])));
        if ($rivals = array_values(array_filter($may, fn ($id) => $open($id) !== []))) {
            return $none($names([$best]) . ' في المقدمة، وقد يسبقه متى اكتمل ما يُعرف عنه: ' . $names($rivals) . '.');
        }

        $second = array_keys($totals)[1] ?? null;
        $lead = $second === null ? null : BigDecimal::of($totals[$best])->minus($totals[$second]);
        if ($lead && $lead->isLessThan(self::LEAST_LEAD)) {
            return $none($names([$best]) . ' و' . $names([$second]) . ' متقاربان: الفارق ' . $lead . ' نقطة فقط.');
        }

        $because = [];
        if (self::turns($rows, $weights, $least, $best)) $because[] = 'يتقدم غيره لو تغيّر وزن أحد المعايير.';
        if ($may) $because[] = 'ما لم يُعرف بعد قد يقلب الترتيب.';
        if (in_array($best, $unbacked, true)) $because[] = 'ما كُتب عنه قول بلا دليل.';

        return ['rows' => $rows, 'best' => $best, 'because' => $because ?: ['لا يقلب الترتيبَ وزنُ معيار واحد ولا أمر مجهول.'],
            'says' => $names([$best]) . ' يتقدم برصيد ' . $totals[$best] . ($lead ? '، بفارق ' . $lead . ' نقطة عن ' . $names([$second]) : '') . '.',
            'sure' => [Evidence::HIGH, Evidence::MEDIUM, Evidence::LOW][min(2, count($because))]];
    }

    /** أيتقدّم غيرُه لو صار وزنُ معيارٍ واحد صفراً أو نصفَه أو ضعفَه؟ */
    private static function turns(array $rows, array $weights, string $least, string $best): bool
    {
        foreach (array_keys($weights) as $criterion) {
            foreach (['0', '0.5', '2'] as $times) {
                $by = $weights;
                $by[$criterion] = (string) BigDecimal::of($by[$criterion])->multipliedBy($times);
                $by = array_filter($by, fn ($w) => BigDecimal::of($w)->isPositive());
                if (! $by) continue;
                [$first, $most] = [null, null];
                foreach ($rows as $id => $r) {
                    $value = $r['blockers'] ? null
                        : Score::weigh($by, $least, array_map(fn ($m) => $m['value'], array_intersect_key($r['marks'], $by)))->value;
                    if ($value !== null && ($most === null || BigDecimal::of($value)->isGreaterThan($most))) [$first, $most] = [$id, $value];
                }
                if ($first !== $best) return true;
            }
        }

        return false;
    }
}
