<?php

namespace App\Support\Fabric;

use InvalidArgumentException;

/**
 * **محتوى واحد = نصٌّ واحد**، كيفما رُتّبت مفاتيحُه. MySQL يعيد ترتيبَ مفاتيح JSON، فالبصمةُ تُحسب هنا ولا يُقارَن نصُّ العمود.
 * الكسرُ مرفوض: المبلغُ نصٌّ عشريّ، والكسرُ يُطبع بأكثر من شكل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/CanonicalJson.php
 */
final class CanonicalJson
{
    /** @param array<array-key, mixed> $payload */
    public static function encode(array $payload): string
    {
        return json_encode(self::normalise($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed> $payload @return string sha256 */
    public static function digest(array $payload): string
    {
        return hash('sha256', self::encode($payload));
    }

    private static function normalise(mixed $value): mixed
    {
        if (is_float($value) || is_object($value)) throw new InvalidArgumentException('لا كسرَ ولا كائنَ في محتوى تُحسب بصمتُه: المبلغُ نصٌّ عشريّ');
        if (! is_array($value)) return $value;
        if (array_is_list($value)) return array_map(self::normalise(...), $value);

        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        $sorted = [];
        foreach ($keys as $key) {
            $one = $value[$key];
            $sorted[(string) $key] = is_string($one) || $one === null ? $one : self::normalise($one);
        }

        return $sorted;
    }
}
