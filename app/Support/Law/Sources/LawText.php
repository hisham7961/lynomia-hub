<?php

namespace App\Support\Law\Sources;

use App\Support\Platform\Digits;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Monitoring/SourceChanges.php
 *
 * نصُّ الصفحة سطوراً، والفرقُ بين قراءتين. السطرُ كاملاً لا مقصوصاً، ونقلُه من مكانه لا يُعدّ تغيُّراً.
 * **ولا يُسقط سطرٌ بكلماته:** «عدد الزيادات» مادّةٌ و«عدد الزوار» عدّاد، ولا يفرّق بينهما إلا من يقرأ. فما يتغيّر كلَّ يومٍ في
 * صفحةٍ بعينها يُعلّمه إنسان (`SourceMarks`)، ويُعرف بشكله (`shape`).
 */
final class LawText
{
    /** أكثرُ ما يُحفظ من كلِّ جهةٍ في التغيُّر الواحد. وما زاد يُقال عددُه */
    public const KEPT = 200;

    public const LINE = 2000;

    /** ما يُكتب به يومُ الصفحة وساعتُها */
    private const DAYS = 'الأحد|الاحد|الاثنين|الإثنين|الثلاثاء|الأربعاء|الاربعاء|الخميس|الجمعة|السبت|sunday|monday|tuesday|wednesday|thursday|friday|saturday|sun|mon|tue|wed|thu|fri|sat';

    private const MONTHS = 'يناير|فبراير|مارس|أبريل|ابريل|إبريل|مايو|يونيو|يوليو|أغسطس|اغسطس|سبتمبر|أكتوبر|اكتوبر|نوفمبر|ديسمبر|كانون الثاني|كانون الأول|شباط|آذار|نيسان|أيار|حزيران|تموز|آب|أيلول|تشرين الأول|تشرين الثاني|محرم|صفر|ربيع الأول|ربيع الآخر|ربيع الثاني|جمادى الأولى|جمادى الآخرة|رجب|شعبان|رمضان|شوال|ذو القعدة|ذو الحجة|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|oct|nov|dec';

    public static function clean(string $text): string
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace(['/[\p{Cf}\p{Co}]+/u', '/\s+/u'], ['', ' '], $line));
            if (preg_match('/[\p{L}\p{N}]/u', $line)) $out[] = $line;
        }

        return implode("\n", $out);
    }

    /**
     * @param  list<string>  $steady  أشكالُ أسطرٍ علّمها إنسانٌ: تتغيّر كلَّ مرّةٍ فلا يُقاس عليها
     * @return array{added: list<array{0: int, 1: string}>, removed: list<array{0: int, 1: string}>, added_count: int, removed_count: int}
     */
    public static function diff(string $was, string $is, array $steady = []): array
    {
        [$old, $new] = [self::keyed($was, $steady), self::keyed($is, $steady)];
        $added = array_values(array_diff_key($new, $old));
        $removed = array_values(array_diff_key($old, $new));

        return ['added' => self::kept($added), 'removed' => self::kept($removed), 'added_count' => count($added), 'removed_count' => count($removed)];
    }

    /** كم بقي من النصّ المعروف فيما قُرئ، من مئة. القليلُ جداً صفحةٌ غيرُها (دخولٌ أو خطأ) لا تعديلٌ في النصّ */
    public static function left(string $was, string $is): int
    {
        [$old, $new] = [self::keyed($was, []), self::keyed($is, [])];
        $size = fn (array $lines): int => array_sum(array_map(fn (array $l) => mb_strlen($l[1]), $lines));
        $all = $size($old);

        return $all === 0 ? 100 : (int) floor(100 * $size(array_intersect_key($old, $new)) / $all);
    }

    /** شكلُ السطر: كلماتُه كما هي، ومكانَ كلِّ رقمٍ أو رمزٍ فيه رقمٌ علامةٌ، ومكانَ اليوم والشهر مثلُها. null: لا شيءَ فيه يتغيّر من نفسه */
    public static function shape(string $line): ?string
    {
        $s = mb_strtolower(Digits::latin($line));
        $s = (string) preg_replace(['/(?<![\p{L}\p{M}])(?:' . self::DAYS . ')(?![\p{L}\p{M}])/u', '/(?<![\p{L}\p{M}])(?:' . self::MONTHS . ')(?![\p{L}\p{M}])/u', '/(?<![\p{L}\p{M}])(?:ص|م|am|pm|صباحاً|مساءً)(?![\p{L}\p{M}])/u'], '@', $s);
        $s = (string) preg_replace('/[a-z0-9_-]*\d[a-z0-9_-]*/', '#', $s);

        return str_contains($s, '#') ? $s : null;
    }

    /** @return list<string> أسطرُ النصّ التي لها هذا الشكل */
    public static function shaped(string $text, string $shape): array
    {
        return array_values(array_filter(explode("\n", $text), fn (string $l) => self::shape($l) === $shape));
    }

    /**
     * كم مرّةً ورد السطرُ جزءٌ من مفتاحه: حذفُ إحدى مادتين متطابقتين تغيُّر
     *
     * @param  list<string>  $steady
     * @return array<string, array{0: int, 1: string}>
     */
    private static function keyed(string $text, array $steady): array
    {
        $out = $times = $seen = [];
        $steady = array_flip($steady);
        $lines = $text === '' ? [] : explode("\n", $text);
        // صار للشكل سطران: أحدُهما قد يكون جديداً في النصّ، فيُقاسان معاً ولا يُختار
        if ($steady !== []) foreach ($lines as $i => $line) if (isset($steady[$s = (string) self::shape($line)])) $seen[$s][] = $i;
        $skip = [];
        foreach ($seen as $at) if (count($at) === 1) $skip[$at[0]] = true;
        foreach ($lines as $i => $line) {
            if (isset($skip[$i])) continue;
            $k = hash('sha256', mb_strtolower(Digits::latin($line)));
            $times[$k] = ($times[$k] ?? 0) + 1;
            $out[$k . ':' . $times[$k]] = [$i + 1, $line];
        }

        return $out;
    }

    /** @param list<array{0: int, 1: string}> $lines @return list<array{0: int, 1: string}> */
    private static function kept(array $lines): array
    {
        return array_map(fn (array $l) => [$l[0], mb_strlen($l[1]) > self::LINE ? mb_substr($l[1], 0, self::LINE) . '…' : $l[1]], array_slice($lines, 0, self::KEPT));
    }
}
