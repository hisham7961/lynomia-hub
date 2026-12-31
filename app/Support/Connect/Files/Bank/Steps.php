<?php

namespace App\Support\Connect\Files\Bank;

use Brick\Math\BigDecimal;

/**
 * خطواتُ الرصيد في يومٍ واحدٍ كما يقولها ملفّ: كلُّ مبلغٍ وما بلغ الرصيدُ بعده.
 *
 * طرفا ملفٍّ قد يقعان في وسط يوم، والرصيدُ يعود إلى ما كان، فتساوي رصيدين لا يقول وحدَه إنّ أحدَ الملفّين بعضُ الآخر في ذلك اليوم.
 * وحيث خطواتُ أحدهما كلُّها في الآخر هو كذلك. وليس في الأصل.
 */
final class Steps
{
    /** يومٌ فيه أكثرُ من كذا لا تُحفظ خطواتُه، فلا يُعرف */
    public const MOST = 100;

    /** @param  list<string>  $amounts  بترتيبها  @return list<string>|null */
    public static function after(?string $opening, array $amounts): ?array
    {
        if ($opening === null || count($amounts) > self::MOST) return null;
        [$balance, $steps] = [BigDecimal::of($opening), []];
        foreach ($amounts as $amount) $steps[] = self::one($amount, $balance = $balance->plus($amount));

        return $steps;
    }

    /** @param  list<string>  $amounts  @return list<string>|null */
    public static function before(?string $closing, array $amounts): ?array
    {
        return $closing === null || count($amounts) > self::MOST ? null : self::after((string) BigDecimal::of($closing)->minus(BigDecimal::sum('0', ...$amounts)), $amounts);
    }

    public static function one(BigDecimal|string $amount, BigDecimal $balance): string
    {
        return BigDecimal::of($amount)->strippedOfTrailingZeros() . '@' . $balance->strippedOfTrailingZeros();
    }
}
