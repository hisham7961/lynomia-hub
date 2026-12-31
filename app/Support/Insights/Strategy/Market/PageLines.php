<?php

namespace App\Support\Insights\Strategy\Market;

use App\Support\Platform\Digits;

/**
 * سطورُ صفحةٍ كما يقرؤها زائرُها، ولكلِّ سطرٍ بصمة. بالبصمات يُعرف ما جدّ وما ذهب بلا أن نحفظ الصفحة. والوقتُ
 * والتاريخُ وحدَهما ليسا خبراً، ولا تغيُّرُ ترتيب السطور.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Watching/{WatchedValue,PagesCompared}.php
 */
final class PageLines
{
    /** ما يُعرض ويُحفظ من السطر الواحد */
    public const SHOWN = 160;

    private const PRINT = 12;

    /** سطرٌ ليس فيه إلا وقتٌ أو تاريخ: يتغيّر كلَّ يومٍ ولا يقول شيئاً */
    private const CLOCK = '~^(?:[\s:،,.\-–|()©]*(?:اخر تحديث|تم التحديث|تحديث|منذ|اليوم|الان|last updated|updated|as of|today|ago|copyright|\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4}|\d{1,2}:\d{2}(?::\d{2})?|(?:19|20)\d\d|\d{1,3} ?(?:ثانيه|ثوان|دقيقه|دقائق|ساعه|ساعات|يوما?|ايام|seconds?|minutes?|mins?|hours?|days?)|\d{1,2} (?:يناير|فبراير|مارس|ابريل|مايو|يونيو|يوليو|اغسطس|سبتمبر|اكتوبر|نوفمبر|ديسمبر|jan\w*|feb\w*|mar\w*|apr\w*|may|june?|july?|aug\w*|sep\w*|oct\w*|nov\w*|dec\w*)|(?:jan\w*|feb\w*|mar\w*|apr\w*|may|june?|july?|aug\w*|sep\w*|oct\w*|nov\w*|dec\w*) \d{1,2}|(?:am|pm|gmt|utc|ص|م)\b))+[\s:،,.\-–|()©]*$~u';

    /**
     * @param  ?string  $words  ما يهمّ من الصفحة، بفواصل. إن كُتب فلا يُقرأ إلا سطرٌ فيه واحدةٌ منها
     * @return array<string, string> بصمةُ السطر ⇒ السطرُ بقدر ما يُعرض
     */
    public static function of(string $text, ?string $words = null): array
    {
        $want = self::words($words);
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace(['/[\p{Cf}\p{Co}]+/u', '/\s+/u'], ['', ' '], $line));
            if (! preg_match('/[\p{L}\p{N}]/u', $line)) continue;
            $plain = self::plain($line);
            if (preg_match(self::CLOCK, $plain) === 1) continue;
            $at = null;
            if ($want !== []) {
                foreach ($want as $w) if (($at = mb_strpos($plain, $w)) !== false) break;
                if ($at === false) continue;
            }
            $out[substr(hash('sha256', $plain), 0, self::PRINT)] ??= self::shown($line, (int) $at);
        }

        return $out;
    }

    /** @return list<string> */
    public static function words(?string $typed): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($w) => self::plain(trim($w)), preg_split('/[,،;؛\n]+/u', (string) $typed) ?: []))));
    }

    /** @param list<string> $prints */
    public static function pack(array $prints): string
    {
        return implode('', $prints);
    }

    /** @return list<string> */
    public static function unpack(?string $kept): array
    {
        return $kept === null || $kept === '' ? [] : str_split($kept, self::PRINT);
    }

    /** بلا تشكيلٍ ولا اختلافِ أرقامٍ وأحرف: الكتابةُ الأخرى للسطر نفسِه ليست تغيُّراً */
    private static function plain(string $s): string
    {
        return mb_strtolower(Digits::latin(hub_ar_norm($s)));
    }

    /** السطرُ الطويل يُعرض منه ما حول الكلمة التي تهمّ */
    private static function shown(string $line, int $at): string
    {
        if (mb_strlen($line) <= self::SHOWN) return $line;
        $from = max(0, min($at - 40, mb_strlen($line) - self::SHOWN + 2));

        return ($from > 0 ? '…' : '') . trim(mb_substr($line, $from, self::SHOWN - 2)) . ($from + self::SHOWN - 2 < mb_strlen($line) ? '…' : '');
    }
}
