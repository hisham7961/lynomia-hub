<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Reading\SmallestUnit;
use App\Support\Connect\Reading\Words;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;

/**
 * مبالغُ صفٍّ واحدٍ يتبع بعضُها بعضاً، لشكل. لا يُقرَّب شيء، ومجموعٌ ينقصه جزءٌ ليس مجموعاً، ولا تُجمع عملتان أبداً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Amounts.php
 */
final class Amounts
{
    /** مبلغٌ بأصغر وحدةٍ كما يعدّها المزوّد: `$places` حيث يخالف ISO 4217. */
    public static function ofSmallest(mixed $given, mixed $currency, ?int $places = null): ?string
    {
        $amount = self::read($given);

        if ($amount === null || ! is_string($currency) || preg_match('/^[a-z]{3}$/iD', $currency) !== 1) {
            return null;
        }

        // لا شيءَ أصغرُ من أصغر وحدة: من يقوله يقصد غيرَها.
        if ($amount->strippedOfTrailingZeros()->getScale() > 0) {
            return null;
        }

        return self::plain($amount->withPointMovedLeft($places ?? SmallestUnit::places(strtoupper($currency))));
    }

    /** @param  list<mixed>  $parts */
    public static function sum(array $parts): ?string
    {
        $sum = BigDecimal::zero();

        foreach ($parts as $part) {
            $amount = self::read($part);

            if ($amount === null) {
                return null;
            }

            $sum = $sum->plus($amount);
        }

        return self::plain($sum);
    }

    public static function less(mixed $from, mixed $what): ?string
    {
        return ($what = self::turned($what)) === null ? null : self::sum([$from, $what]);
    }

    public static function turned(mixed $given): ?string
    {
        $amount = self::read($given);

        return $amount === null ? null : self::plain($amount->negated());
    }

    /** تحت الصفر أو عنده أو فوقه، أو null حيث ليس مبلغاً. */
    public static function sign(mixed $given): ?int
    {
        return self::read($given)?->getSign();
    }

    public static function compare(mixed $one, mixed $other): ?int
    {
        [$one, $other] = [self::read($one), self::read($other)];

        return $one === null || $other === null ? null : $one->compareTo($other);
    }

    /**
     * مبلغٌ يُحسب به. وما ليس مبلغاً، أو لا يُعقل أن يُقصد، يُرفض كرقمٍ مكسور.
     *
     * @throws NumberFormatException
     */
    public static function number(mixed $given): BigDecimal
    {
        return self::read($given) ?? throw NumberFormatException::invalidFormat(is_scalar($given) ? mb_strimwidth((string) $given, 0, 40) : get_debug_type($given));
    }

    private static function read(mixed $given): ?BigDecimal
    {
        // الحدودُ نفسُها كما في كلِّ مكان: بضعةُ أحرفٍ قد تطلب رقماً يملأ الذاكرة.
        return is_int($given) || (is_string($given) && preg_match(Words::NUMBER, $given) === 1) ? BigDecimal::of($given) : null;
    }

    private static function plain(BigDecimal $amount): string
    {
        return (string) $amount;
    }
}
