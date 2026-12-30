<?php

namespace App\Support\Ai\Verify;

/**
 * طيُّ النصِّ للمقارنة: أرقامٌ لاتينيّة، وبلا تشكيلٍ ولا تطويل، والهمزاتُ والتاءُ والألفُ المقصورةُ بصورةٍ واحدة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/LegalClaims.php (`fold`)
 */
final class Text
{
    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    public static function fold(string $text): string
    {
        $text = strtr(mb_strtolower($text), self::DIGITS);
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}\x{200E}\x{200F}\x{2066}-\x{2069}]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', '’' => "'"]);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** وأشدُّ طيّاً، لما يكتبه الناسُ على وجهين: «رائد» و«رايد»، و«مؤمن» و«مومن» */
    public static function loose(string $text): string
    {
        return strtr(self::fold($text), ['ئ' => 'ي', 'ؤ' => 'و']);
    }
}
