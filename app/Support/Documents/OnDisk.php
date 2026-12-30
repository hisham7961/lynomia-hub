<?php

namespace App\Support\Documents;

use Generator;

/**
 * **كلُّ ملفٍّ تحت مجلّد، وما خلف الروابط منه.** مجلّدٌ نُقل إلى قرصٍ أوسع ووُضع مكانَه رابطٌ ما زال يُحفظ فيه ويُقدَّم
 * منه، فمن مرّ على الملفات وتجاوزه قال «اكتمل» ولم يمسّ ما فيه.
 */
final class OnDisk
{
    /**
     * أسماءُ المجلّد كلُّها أوّلاً: يُبدَّل ما فيه ونحن نمرّ عليه. ورابطٌ إلى ما مررنا به لا يدور بنا.
     *
     * @return Generator<string, string> المسارُ كما يُطلب ⇒ مكانُه الحقيقيّ. ومجلّدٌ لا يُقرأ يُعطى هو نفسُه، فلا يُظنّ فارغاً
     */
    public static function under(string $folder): Generator
    {
        $seen = [];
        $folder = rtrim($folder, '/');
        $real = realpath($folder);
        if ($real !== false && is_dir($real)) yield from self::walk($folder, $real, $seen);
    }

    /**
     * @param array<string, true> $seen مجلّداتٌ مررنا بها، بأماكنها الحقيقية
     * @return Generator<string, string>
     */
    private static function walk(string $asked, string $real, array &$seen): Generator
    {
        if (isset($seen[$real])) return;
        $seen[$real] = true;
        $names = @scandir($real);
        if ($names === false) {
            yield $asked => $real;

            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $real . '/' . $name;
            if (is_link($path)) $path = realpath($path);
            if ($path === false) continue;   // رابطٌ إلى ما ليس هناك
            if (is_dir($path)) {
                yield from self::walk($asked . '/' . $name, $path, $seen);
            } else {
                yield $asked . '/' . $name => $path;
            }
        }
    }
}
