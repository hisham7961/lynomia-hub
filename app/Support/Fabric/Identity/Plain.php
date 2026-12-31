<?php

namespace App\Support\Fabric\Identity;

use App\Support\Fabric\Intake\Persons;
use App\Support\Platform\Digits;

/**
 * ما يُقارَن لا ما يُعرض: رقمُ طلبٍ ورمزُ صنفٍ وباركودٌ واسم، كلٌّ بصورةٍ واحدةٍ كيفما كُتب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Told.php (كان نصَّ SQL)
 */
final class Plain
{
    /** رقمُ طلب: بلا `#` حوله، ولا فرقَ بين كبيرٍ وصغير */
    public static function number(?string $said): ?string
    {
        return self::orNull(mb_strtolower((string) preg_replace('/^[\s#]+|[\s#]+$/u', '', Digits::latin((string) $said))));
    }

    /**
     * رقمُ طلبٍ كُتب في خانةٍ حرّة. ما لا رقمَ فيه، أو فيه ما يُوصَل به إلى أحد، أو كان كلاماً، ليس رقمَ طلب ولا يُحفظ.
     */
    public static function reference(?string $said): ?string
    {
        $number = self::number($said);
        if ($number === null || strlen($number) > 120 || preg_match('/\d/', $number) !== 1 || Persons::isReachedBy($number)) return null;
        $words = preg_match_all('/\s+/u', $number) + 1;

        // جملةٌ، أو كلمتان بينهما ما قد يكون هاتفاً كيفما فُرّقت أرقامُه
        return $words > 3 || ($words > 1 && preg_match('/\d{7}/', (string) preg_replace('/(?<=\d)[\s().+-]+(?=\d)/u', '', $number)) === 1) ? null : $number;
    }

    /** كيف قد يكون الرقمُ نفسُه مكتوباً في متجر، ليجده فهرسُه @return list<string> */
    public static function spellings(string $number): array
    {
        $as = array_unique([$number, mb_strtoupper($number), ucfirst($number), Digits::arabic($number)]);

        return array_merge(...array_map(static fn (string $one): array => [$one, "#{$one}"], array_values($as)));
    }

    public static function code(?string $said): ?string
    {
        return self::orNull(mb_strtolower(trim((string) $said)));
    }

    /** باركودٌ صحّت خانةُ تحقّقه، بأربعَ عشرةَ خانة، وإلا فلا شيء */
    public static function gtin(?string $said): ?string
    {
        $digits = (string) preg_replace('/[\s-]+/u', '', Digits::latin((string) $said));
        if (preg_match('/^(\d{8}|\d{12,14})$/', $digits) !== 1 || trim($digits, '0') === '') return null;
        $code = str_pad($digits, 14, '0', STR_PAD_LEFT);
        $sum = 0;
        for ($i = 0; $i < 13; $i++) $sum += (int) $code[$i] * ($i % 2 === 0 ? 3 : 1);

        return (10 - $sum % 10) % 10 === (int) $code[13] ? $code : null;
    }

    /**
     * أباركودٌ صنعه المتجرُ لنفسه؟ المُبتدئُ بـ2، وبـ02 و04 من بين ذي الاثنتي عشرةَ خانة، وبـ0 و2 من بين ذي الثمان: يتكرّر
     * في كلِّ متجر.
     *
     * والأصلُ يعدّ معها كلَّ ما يبدأ بـ4، وفيه بلدانٌ كألمانيا واليابان.
     */
    public static function isMadeInHouse(string $gtin): bool
    {
        return preg_match('/^(02|00[24]|000000[02])/', $gtin) === 1;
    }

    /** اسمٌ بلا علاماته، وبهمزاتٍ وتاءٍ وياءٍ من صورةٍ واحدة */
    public static function name(?string $said): ?string
    {
        $name = mb_strtolower(Digits::latin((string) $said));
        $name = (string) preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]+/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);

        return self::orNull(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name)));
    }

    /** الأرقامُ في الاسم: ٥٠ مل و١٠٠ مل صنفان */
    public static function sizes(string $name): string
    {
        return trim((string) preg_replace('/[^0-9]+/', ' ', $name));
    }

    private static function orNull(string $said): ?string
    {
        return $said === '' ? null : $said;
    }
}
