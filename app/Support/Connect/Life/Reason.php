<?php

namespace App\Support\Connect\Life;

use App\Support\Connect\Build\LooksLikeAKey;

/**
 * لماذا فعل شخصٌ شيئاً لحساب، بكلماته. تبقى، فلا يُقبل فيها مفتاحٌ أُلصق خطأً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/{Life/Reason,Build/LooksLikeAKey}.php
 */
final class Reason
{
    public const MOST = 300;

    public static function of(string $told): string
    {
        $told = trim($told);
        $told !== '' || throw NotSo::because('reason_missing');
        mb_strlen($told) <= self::MOST || throw NotSo::because('reason_too_long');
        preg_match(LooksLikeAKey::FORMS, $told) !== 1 || throw NotSo::because('key_in_reason');

        return $told;
    }
}
