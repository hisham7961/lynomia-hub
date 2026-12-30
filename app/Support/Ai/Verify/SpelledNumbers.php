<?php

namespace App\Support\Ai\Verify;

/**
 * مقاديرُ بالكلمات لا تُحسب: «نصف مليون»، «مئات الآلاف»، "several hundred thousand" — تُسمّى ولا تُخمَّن قيمتُها.
 * وما له معنىً واحدٌ قرأه {@see AmountsInWords} قبلها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/SpelledNumbers.php (`large` وحدَها)
 */
final class SpelledNumbers
{
    private const EN = 'one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|(?:thir|four|fif|six|seven|eigh|nine)teen|twenty|thirty|fou?rty|fifty|sixty|seventy|eighty|ninety|dozen';

    private const EN_UNITS = 'dinars?|fils|dollars?|euros?|pounds?|riyals?|rials?|dirhams?|cents?|kwd|bhd|omr|sar|aed|qar|usd|eur|gbp|per ?cent|percentage|units?|pieces?|%';

    /** Folded as `Text::fold()` does: without marks, and each letter in one form. */
    private const AR = 'واحده?|اثن(?:ان|ين|ا|ي)|اثنت(?:ان|ين|ا|ي)|ثلاثه?|اربعه?|خمسه?|سته?|سبعه?|ثمان(?:يه|ي)?|تسعه?|عشره?|عشر(?:ون|ين)|ثلاث(?:ون|ين)|اربع(?:ون|ين)|خمس(?:ون|ين)|ست(?:ون|ين)|سبع(?:ون|ين)|ثمان(?:ون|ين)|تسع(?:ون|ين)|بضعه?|عشرات';

    private const AR_LARGE = '(?:ثلاث|اربع|خمس|ست|سبع|ثمان|ثماني|تسع)?(?:مئه|مائه|ميه)|مئات|(?:مئت|مائت)(?:ان|ين|ا|ي)|الف|الاف|الف(?:ان|ين|ا|ي)|مليون|ملايين|مليون(?:ان|ين|ا|ي)|مليار|مليارات|مليار(?:ان|ين|ا|ي)|تريليون';

    /** Behind digits it is read with them: "450 thousand". */
    private const NOT_BEHIND_DIGITS = '(?<!\d)(?<!\d[ \x{00A0}\x{202F}-])';

    /** A thousand and more in one, two or many, and hundreds of something, in whichever case. */
    private const AR_SCALES = '(?:الف|مليون|مليار|بليون|تريليون|ترليون)(?:ان|ين|ا|ي)?|الاف|ملايين|مليارات|بلايين|تريليونات|مئات';

    /** Large ones that nobody worked out, with the words that say how many of them: "several hundred thousand", "نصف مليون". */
    private const LARGE = '(?:(?<![\p{L}])(?:(?:half|quarters?|thirds?|several|few|many|some|dozens?|tens|hundreds?|thousands?)[ -](?:of )?)*(?:an? |one )?'.self::NOT_BEHIND_DIGITS.'(?:thousands?|millions?|billions?|trillions?)(?![\p{L}])'
        .'|(?<![\p{L}])(?:(?:'.self::AR.'|'.self::AR_LARGE.'|نصف|ربع|ثلث|عده)[^\p{L}.\d]{1,4})?'.self::NOT_BEHIND_DIGITS.'(?<![\p{L}])[وف]?(?:[بك]?ال|لل|[بلك])?(?:'.self::AR_SCALES.')(?![\p{L}]))';

    /** So many of a currency, and nobody says how many. */
    private const MANY = '(?<![\p{L}])(?:(?:several|few|many|some) hundred|(?:tens|dozens|hundreds) of) (?:[a-z]+i )?(?:'.self::EN_UNITS.')(?![\p{L}])';

    /**
     * Amounts of a thousand and more that stand in words and nobody read, as they stand. One that only says "a thousand" is
     * told as what it is worth.
     *
     * @return list<string>
     */
    public static function large(string $text): array
    {
        preg_match_all('/'.self::MANY.'|'.self::LARGE.'/u', Text::fold(AmountsInWords::inDigits($text)), $found);
        $plain = ['a thousand' => '1000', 'الف' => '1000', 'a million' => '1000000', 'مليون' => '1000000', 'a billion' => '1000000000', 'مليار' => '1000000000'];

        return array_values(array_unique(array_map(static fn (string $one): string => $plain[preg_replace('/^one (?=\p{L}+$)/u', 'a ', $one)] ?? $one, $found[0])));
    }
}
