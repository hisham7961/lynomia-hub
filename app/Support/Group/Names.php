<?php

namespace App\Support\Group;

use App\Support\Ai\Verify\Text;

/** اسمُ شركةٍ للمقابلة: بلا تشكيلٍ ولا ترقيمٍ ولا فرقٍ بين صور الحروف. يُسأل به الإنسان، ولا يُحكم به وحده */
final class Names
{
    public static function plain(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::fold($name))));
    }

    /** أيشبهه؟ هو نفسُه، أو أحدُهما في الآخر كاملَ الكلمات. والاسمان من `plain`: يُسوّى الاسمُ مرّةً لا مع كلِّ مقابلة */
    public static function resembles(string $a, string $b): bool
    {
        if ($a === '' || $b === '') return false;
        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];

        return $short === $long || (mb_strlen($short) >= 4 && str_contains(" $long ", " $short "));
    }
}
