<?php

namespace App\Support\Connect\Files\Bank;

use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;

/**
 * خطواتُ الرصيد في يومٍ واحدٍ كما يقولها ملفّ: كلُّ مبلغٍ وما بلغ الرصيدُ بعده.
 *
 * طرفا ملفٍّ قد يقعان في وسط يوم، والرصيدُ يعود إلى ما كان، فتساوي رصيدين لا يقول وحدَه إنّ أحدَ الملفّين بعضُ الآخر في ذلك اليوم.
 * وحيث خطواتُ أحدهما كلُّها في الآخر، بكلامها، هو كذلك. وليس في الأصل.
 */
final class Steps
{
    /** يومٌ فيه أكثرُ من كذا لا تُحفظ خطواتُه، فلا يُعرف */
    public const MOST = 100;

    /**
     * @param  list<array{string, ?string}>  $moved  كلُّ مبلغٍ وكلامُه، بترتيبها
     * @return list<string>|null
     */
    public static function after(?string $opening, array $moved): ?array
    {
        if ($opening === null || count($moved) > self::MOST) return null;
        [$balance, $steps] = [BigDecimal::of($opening), []];
        foreach ($moved as [$amount, $words]) $steps[] = self::one($amount, $balance = $balance->plus($amount), $words);

        return $steps;
    }

    /**
     * @param  list<array{string, ?string}>  $moved
     * @return list<string>|null
     */
    public static function before(?string $closing, array $moved): ?array
    {
        return $closing === null || count($moved) > self::MOST ? null : self::after((string) BigDecimal::of($closing)->minus(BigDecimal::sum('0', ...array_column($moved, 0))), $moved);
    }

    /** @param  ?string  $words  {@see self::wordsOf()} */
    public static function one(BigDecimal|string $amount, BigDecimal $balance, ?string $words): string
    {
        return BigDecimal::of($amount)->strippedOfTrailingZeros() . '@' . $balance->strippedOfTrailingZeros() . ($words === null ? '' : "@{$words}");
    }

    /**
     * علامةٌ قصيرةٌ لكلام حركةٍ لا رقمَ لها: به وحدَه تُعرف. وما له رقمٌ من البنك لا كلامَ له هنا، فالصيغُ تكتبه كلٌّ بطريقتها.
     */
    public static function wordsOf(?string $reference, ?string $about): string
    {
        return substr(hash('sha256', mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $reference ?? $about ?? '')))), 0, 8);
    }

    /**
     * أهي المبالغُ نفسُها، بأيِّ ترتيبٍ كُتبت؟
     *
     * @param  list<string>  $its
     * @param  list<string>  $their
     */
    public static function areOfOneMoney(array $its, array $their): bool
    {
        [$one, $other] = array_map(static fn (array $all): array => array_map(static fn (string $step): string => explode('@', $step)[0], $all), [$its, $their]);
        sort($one, SORT_STRING);
        sort($other, SORT_STRING);

        return $one === $other;
    }

    /**
     * أكلُّ خطوات أحدهما في الآخر؟
     *
     * @param  list<string>  $its
     * @param  list<string>  $their
     */
    public static function areWithin(array $its, array $their): bool
    {
        $words = [];
        foreach ($their as $one) {
            [$amount, $balance, $said] = [...explode('@', $one), null];
            $words["{$amount}@{$balance}"][] = $said;
        }

        return Arr::every($its, static function (string $one) use ($words): bool {
            [$amount, $balance, $said] = [...explode('@', $one), null];
            $those = $words["{$amount}@{$balance}"] ?? [];

            return $said === null ? $those !== [] : in_array($said, $those, true) || in_array(null, $those, true);
        });
    }
}
