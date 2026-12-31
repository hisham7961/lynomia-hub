<?php

namespace App\Support\Law\Sources;

use App\Support\Platform\Digits;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Monitoring/SourceChanges.php
 *
 * نصُّ الصفحة سطوراً، والفرقُ بين قراءتين. السطرُ كاملاً لا مقصوصاً، وتاريخٌ وحدَه في سطرٍ خبر: قد يكون يومَ سريان.
 * ولا يُسقط إلا عدّادُ الصفحة وختمُ وقتها. ونقلُ السطر من مكانه لا يُعدّ تغيُّراً.
 */
final class LawText
{
    /** أكثرُ ما يُحفظ من كلِّ جهةٍ في التغيُّر الواحد. وما زاد يُقال عددُه */
    public const KEPT = 200;

    private const LINE = 2000;

    /** ما يتغيّر كلَّ يومٍ في صفحةٍ لم يتغيّر نصُّها */
    private const STAMP = '/^(?:آخر تحديث|اخر تحديث|تاريخ اليوم|الوقت الآن|عدد الزو|عدد الزي|last updated|last modified|page views|visitors|©|copyright)/iu';

    public static function clean(string $text): string
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace(['/[\p{Cf}\p{Co}]+/u', '/\s+/u'], ['', ' '], $line));
            if (preg_match('/[\p{L}\p{N}]/u', $line) && ! preg_match(self::STAMP, $line)) $out[] = $line;
        }

        return implode("\n", $out);
    }

    /** @return array{added: list<array{0: int, 1: string}>, removed: list<array{0: int, 1: string}>, added_count: int, removed_count: int} */
    public static function diff(string $was, string $is): array
    {
        [$old, $new] = [self::keyed($was), self::keyed($is)];
        $added = array_values(array_diff_key($new, $old));
        $removed = array_values(array_diff_key($old, $new));

        return ['added' => self::kept($added), 'removed' => self::kept($removed), 'added_count' => count($added), 'removed_count' => count($removed)];
    }

    /** كم مرّةً ورد السطرُ جزءٌ من مفتاحه: حذفُ إحدى مادتين متطابقتين تغيُّر @return array<string, array{0: int, 1: string}> */
    private static function keyed(string $text): array
    {
        $out = $times = [];
        foreach ($text === '' ? [] : explode("\n", $text) as $i => $line) {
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
