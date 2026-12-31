<?php

namespace App\Support\Insights\Changes;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **أيبعد هذا الرقمُ عمّا اعتاده؟** درجةُ Iglewicz–Hoaglin: البعدُ عن الوسيط مقيساً بوسيط الأبعاد، و٣٫٥ حدُّها المعروف.
 * الوسيطُ لا يجرّه شهرٌ شاذّ كما يجرّ المتوسّط، فلا يخفي الشاذُّ نفسَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Forecast/AnomalyDetector.php
 */
final class Outlier
{
    /** ما دونه من الأشهر السابقة لا يقول ما المعتاد */
    public const LEAST = 8;

    private const LIMIT = '3.5';

    private const SCALE = 6;

    /** @param non-empty-list<BigDecimal> $values */
    public static function median(array $values): BigDecimal
    {
        usort($values, fn (BigDecimal $a, BigDecimal $b) => $a->compareTo($b));
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : $values[$mid - 1]->plus($values[$mid])->dividedBy(2, self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * أأعلى ممّا اعتيد؟ وما وسيطُه صفرٌ لا معتادَ له، فلا يُحكم عليه.
     *
     * @param  non-empty-list<BigDecimal>  $before
     */
    public static function isHigh(BigDecimal $now, array $before): bool
    {
        $usual = self::median($before);
        if (! $usual->isPositive() || ! $now->isGreaterThan($usual)) return false;
        $gaps = array_map(fn (BigDecimal $v) => $v->minus($usual)->abs(), $before);
        $spread = self::median($gaps);
        $weight = '0.6745';
        if ($spread->isZero()) {   // أكثرُ من نصف الأشهر سواء: يُقاس بمتوسّط البعد
            $spread = array_reduce($gaps, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero())->dividedBy(count($gaps), self::SCALE, RoundingMode::HalfUp);
            $weight = '0.7979';
        }
        // إيجارٌ لا يتغيّر فلساً بُعدُه صفر: أدنى ما يُقاس به واحدٌ في المئة من المعتاد
        $least = $usual->dividedBy(100, self::SCALE, RoundingMode::Up);
        if ($spread->isLessThan($least)) $spread = $least;

        return $now->minus($usual)->multipliedBy($weight)->isGreaterThanOrEqualTo($spread->multipliedBy(self::LIMIT));
    }
}
