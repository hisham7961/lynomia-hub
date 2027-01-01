<?php

namespace App\Support\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **جزءٌ من كلٍّ، بخانةٍ عشريّة، والتقريبُ لا يغيّر جهتَه**: خسارةُ ٠٫٠٤٪ لا تُكتب «0.0» فتُقرأ «لا خسارة»، وما بقي منه شيءٌ لا يُكتب «100.0».
 * حيث يقول التقريبُ غيرَ ذلك تُزاد الخاناتُ حتى يصدق.
 */
final class Percent
{
    private const FINEST = 6;

    /** @param BigDecimal $whole ليس صفراً */
    public static function of(BigDecimal $part, BigDecimal $whole): string
    {
        $x = $part->multipliedBy(100);
        $lies = fn (BigDecimal $r) => ($r->isZero() && ! $part->isZero()) || ($r->abs()->isEqualTo(100) && ! $part->abs()->isEqualTo($whole->abs()));
        for ($n = 1; $n <= self::FINEST; $n++) if (! $lies($r = $x->dividedBy($whole, $n, RoundingMode::HalfUp))) return (string) $r;

        return (string) $x->dividedBy($whole, self::FINEST, $r->isZero() || $x->abs()->isGreaterThan($whole->abs()->multipliedBy(100)) ? RoundingMode::Up : RoundingMode::Down);
    }
}
