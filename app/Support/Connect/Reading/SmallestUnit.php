<?php

namespace App\Support\Connect\Reading;

/**
 * كم منزلةً أصغرُ وحدةٍ لعملةٍ خلف وحدتها، كما في ISO 4217. وما يحفظه أودو لنفسه يقول كيف يقرّب ذلك الحسابُ ولا يقول
 * شيئاً عن المزوّد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/SmallestUnit.php
 */
final class SmallestUnit
{
    private const NONE = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    private const THREE = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    private const FOUR = ['CLF', 'UYW'];

    public static function places(string $currency): int
    {
        return match (true) {
            in_array($currency, self::NONE, true) => 0,
            in_array($currency, self::THREE, true) => 3,
            in_array($currency, self::FOUR, true) => 4,
            default => 2,
        };
    }
}
