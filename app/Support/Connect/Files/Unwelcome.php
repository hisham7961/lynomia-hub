<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Files\Written\Digits;

/**
 * ما لا يؤخذ من ملفٍّ أبداً كيفما دخله: رقمُ بطاقة دفع، ورمزُها، وكلمةُ مرور.
 *
 * يُعرف العمودُ من عنوانه أو من خلاياه: رقمٌ يصادف أن يستقيم كرقم بطاقةٍ يقف وحدَه بين غيره، وأرقامُ البطاقات لا. وفي
 * كلام البنك يبقى من رقمٍ كهذا آخرُ أربعة أرقام.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Unwelcome.php
 */
final class Unwelcome
{
    private const HEADINGS = [
        'cvv', 'cvv2', 'cvc', 'cvc2', 'cid', 'security code', 'card number', 'card no', 'card no.', 'cardnumber', 'pan', 'credit card', 'credit card number', 'debit card number', 'pin', 'pin code', 'otp',
        'password', 'passwd', 'passcode', 'secret', 'api key', 'token', 'access token', 'رقم البطاقة', 'رقم بطاقة الائتمان', 'رمز الامان', 'رمز التحقق', 'الرقم السري', 'كلمة المرور', 'كلمة السر', 'رمز الدخول',
    ];

    /** أوائلُ أرقام البطاقات، وطولُ كلٍّ منها */
    private const CARD = '/^(?:4\d{12}(?:\d{3}){0,2}|5[1-5]\d{14}|2(?:22[1-9]|2[3-9]\d|[3-6]\d\d|7[01]\d|720)\d{12}|3[47]\d{13}|3(?:0[0-5]|[68]\d)\d{11}|6(?:011|5\d\d|4[4-9]\d)\d{12}|62\d{14,17}|(?:50|5[6-9]|6[0-9])\d{10,17}|9792\d{12})$/D';

    /** كم خليّةً تُسمع من عمودٍ قبل أن يقول نوعُها شيئاً */
    private const ENOUGH = 3;

    public static function byItsHeading(string $heading): bool
    {
        return in_array(TableFile::plain($heading), self::HEADINGS, true);
    }

    public static function isACard(string $said): bool
    {
        $digits = str_replace([' ', '-'], '', Digits::of($said));

        return strlen($digits) >= 12 && preg_match(self::CARD, $digits) === 1 && self::addsUp($digits);
    }

    /** أكثيرٌ من خلايا العمود بطاقاتٌ حتى يكون عمودَ بطاقات؟ */
    public static function byItsCells(int $cards, int $cells): bool
    {
        return $cards > 0 && ($cells < self::ENOUGH ? $cards === $cells : $cards * 10 >= $cells * 6);
    }

    /** الكلامُ ولم يبقَ من رقم بطاقةٍ فيه إلا آخرُه */
    public static function without(string $said): string
    {
        // أقصرُها اثنا عشر رقماً
        if (strlen($said) < 12) return $said;

        // وبالأرقام العربيّة أيضاً. ونصٌّ لا تُقرأ حروفُه يُنظر فيه كما هو
        $all = preg_match('//u', $said) === 1 ? ['0-9٠-٩۰-۹', " \u{00A0}\u{202F}-", 'u'] : ['0-9', ' -', ''];
        $number = "/(?<![{$all[0]}])[{$all[0]}](?:[{$all[1]}]?[{$all[0]}]){11,18}(?![{$all[0]}])/{$all[2]}";

        return (string) preg_replace_callback($number, static fn (array $found): string => self::isACard($found[0]) ? '****' . substr((string) preg_replace('/\D/', '', Digits::of($found[0])), -4) : $found[0], $said);
    }

    private static function addsUp(string $digits): bool
    {
        $sum = 0;
        for ($at = strlen($digits) - 1, $isSecond = false; $at >= 0; $at--, $isSecond = ! $isSecond) {
            $digit = (int) $digits[$at] * ($isSecond ? 2 : 1);
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        return $sum % 10 === 0;
    }
}
