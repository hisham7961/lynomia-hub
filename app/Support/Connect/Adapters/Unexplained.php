<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Adapters\Shapes\Amounts;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * ما لا تفسّره أجزاءُ دفعةٍ من مبلغها. المزوّدون يأتون بأنواع حركاتٍ جديدةٍ بلا كلمة، ودفعةٌ أجزاؤها أقلُّ منها لا بدّ
 * أن تُظهر ذلك. فتصير جزءاً بكلمةٍ لا يصفها بيان، فهي `other` وتُقال كلمةً لا يعرفها أحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Unexplained.php
 */
final class Unexplained
{
    public const KEY = 'unexplained';

    public const WORD = 'not_explained';

    /**
     * @param  list<mixed>  $parts
     * @return ?string null حيث لا يبقى شيء، أو حيث أحدُ المبالغ ليس مبلغاً
     */
    public static function of(mixed $whole, array $parts): ?string
    {
        try {
            $rest = array_reduce($parts, static fn (BigDecimal $rest, mixed $part): BigDecimal => $rest->minus(Amounts::number($part)), Amounts::number($whole));
        } catch (MathException) {
            return null;
        }

        return $rest->isZero() ? null : (string) $rest;
    }
}
