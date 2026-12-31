<?php

namespace App\Support\Connect\Life;

/**
 * لماذا فعل شخصٌ شيئاً لحساب، بكلماته. تبقى، فلا يُقبل فيها مفتاحٌ أُلصق خطأً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/{Life/Reason,Build/LooksLikeAKey}.php
 */
final class Reason
{
    public const MOST = 300;

    /** كيف تبدأ مفاتيحُ المزوّدين المعروفين، وما هو حقٌّ بشكله */
    private const LOOKS_LIKE_A_KEY = '#(?:\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{10,}|\bsk-[A-Za-z0-9_-]{16,}|\bAKIA[0-9A-Z]{16}\b|\bAIza[0-9A-Za-z_-]{30,}|\bya29\.[0-9A-Za-z_-]{20,}|\bgh[pousr]_[A-Za-z0-9]{30,}|\bgithub_pat_[A-Za-z0-9_]{30,}|\bxox[abprs]-[A-Za-z0-9-]{10,}|\bshp(?:at|ca|pa|ss)_[A-Fa-f0-9]{20,}|\bwhsec_[A-Za-z0-9]{16,}|\bEAA[A-Za-z0-9]{40,}|\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}|-----BEGIN [A-Z ]*PRIVATE KEY|\b(?:Bearer|Basic)\s+[A-Za-z0-9._~+/=-]{16,}|https?://[^/\s:@]+:[^@\s/]+@)#';

    public static function of(string $told): string
    {
        $told = trim($told);
        $told !== '' || throw NotSo::because('reason_missing');
        mb_strlen($told) <= self::MOST || throw NotSo::because('reason_too_long');
        preg_match(self::LOOKS_LIKE_A_KEY, $told) !== 1 || throw NotSo::because('key_in_reason');

        return $told;
    }
}
