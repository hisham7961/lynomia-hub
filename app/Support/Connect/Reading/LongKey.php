<?php

namespace App\Support\Connect\Reading;

/**
 * مفتاحٌ من عدّة أشياء. الحرفُ العربيّ ستُّ علاماتٍ في عنوان، فقد يطول مسارُ صفحةٍ وحده عن المفتاح: فتقوم بصمةٌ مكانَه،
 * واحدةً كلّما قيل الشيءُ نفسُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/LongKey.php
 */
final class LongKey
{
    public const MOST = 191;

    /** @param  list<string>  $parts */
    public static function of(array $parts): string
    {
        $key = implode('|', $parts);

        return count($parts) > 1 && mb_strlen($key) > self::MOST ? 'd:'.hash('sha256', $key) : $key;
    }
}
