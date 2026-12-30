<?php

namespace App\Support\Connect\Reading;

use JsonException;

/**
 * JSON بلا كسور الآلة: `12.10` تصل نصّاً كما كُتبت. والعددُ الصحيحُ يبقى عدداً إلا إن طال، فيصير نصّاً أيضاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Exact.php
 */
final class Exact
{
    private const DEPTH = 64;

    /** @throws JsonException */
    public static function json(string $text): mixed
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $held = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|-?\d++(?:\.\d++(?:[eE][+-]?\d++)?|[eE][+-]?\d++)/s', '"$0"', $text);

        // ما لا يُمشى فيه يُقال كما هو: مكسور.
        return json_decode($held ?? $text, true, self::DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
