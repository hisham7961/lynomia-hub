<?php

namespace App\Support\Connect\Files;

use Generator;

/**
 * جدولٌ حفظه شخصٌ CSV أو XLSX، يُقرأ صفّاً صفّاً نصّاً كما تقوله خلاياه. ولا يُخمَّن هنا شيء: معنى النصّ يسأل عنه من يقرأ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/Tables/TableFile.php
 */
final class TableFile
{
    /** ما يفصل عمودين في CSV. وكلُّ جدولِ بياناتٍ يكتب ما يستعمله بلدُه */
    private const SEPARATORS = [',', ';', "\t", '|'];

    /** إلى أين يُبحث عنه حيث تقف كلماتٌ فوق الجدول */
    private const LINES_ABOVE = 30;

    /**
     * كلُّ صفٍّ يقول شيئاً، وورقتُه، والسطرُ الذي يجده به شخص.
     *
     * @return Generator<int, array{sheet: int, line: int, cells: list<string>}>
     *
     * @throws FileRefused
     */
    public static function rows(string $path, string $format): Generator
    {
        if ($format === Format::XLSX) {
            yield from (new Workbook($path))->rows();

            return;
        }
        foreach (self::lines($path) as $line => $cells) {
            $said = implode('', $cells);
            if ($said === '') continue;
            if (! mb_check_encoding($said, 'UTF-8')) throw new FileRefused(FileRefused::LETTERS, $line);

            yield ['sheet' => 1, 'line' => $line, 'cells' => $cells];
        }
    }

    /**
     * الكلمةُ كما تُقارن: بلا علامةٍ لا تُرى تضعها برامجُ الجداول حولها (واتّجاهُ الكتابة منها)، وبلا تشكيلٍ ولا همزةِ ألفٍ
     * يكتبها بعضُهم ويتركها بعضُهم، وبأحرفٍ صغيرة.
     */
    public static function plain(string $said): string
    {
        $said = str_replace(["\u{FEFF}", "\u{0640}", '_'], ['', '', ' '], $said);
        $said = (string) preg_replace(['/[\x{064B}-\x{0652}\x{0670}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}]/u', '/[أإآٱ]/u', '/\s+/u'], ['', 'ا', ' '], $said);

        return mb_strtolower(trim($said));
    }

    /** ما يُرى من النصّ: بلا علامةٍ لا تُرى، وكلُّ فراغٍ فيه فراغٌ كغيره. كما يقرأ بابُ الحقائق أرقامَه */
    public static function seen(string $said): string
    {
        return trim((string) preg_replace(['/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]+/u', '/\p{Zs}/u'], ['', ' '], $said));
    }

    /** ما يفصل الأعمدة، من أوّل سطرٍ فيه واحدٌ منها: هو الذي يسمّيها */
    public static function separator(string $path): string
    {
        $file = @fopen($path, 'rb');
        if ($file === false) return self::SEPARATORS[0];

        $counts = [0];
        for ($line = 0; $line < self::LINES_ABOVE && max($counts) === 0 && ($first = fgets($file, 65_536)) !== false; $line++) {
            // علامةٌ داخل اقتباسٍ من الاسم
            $names = (string) preg_replace('/"[^"]*"/', '', $first);
            $counts = array_map(static fn (string $separator): int => substr_count($names, $separator), self::SEPARATORS);
        }
        fclose($file);

        return self::SEPARATORS[(int) array_search(max($counts), $counts, true)];
    }

    /**
     * أسطرُ النصّ. وما في خليّةٍ هو ما كتبه أحدٌ ولو كان معادلة. والسطرُ الفارغُ سطرٌ عند من يعدّها على شاشته.
     *
     * @return Generator<int, list<string>> بالسطر الذي يبدأ به الصفّ، من واحد
     */
    private static function lines(string $path): Generator
    {
        $file = @fopen($path, 'rb') ?: throw new FileRefused(FileRefused::BROKEN);

        try {
            // علامةٌ تضعها بعضُ البرامج قبل أوّل كلمة، وليست منها
            fread($file, 3) === "\u{FEFF}" || rewind($file);
            $between = self::separator($path);
            [$line, $ceiling] = [1, new Ceiling];
            while (($cells = fgetcsv($file, null, $between, '"', '')) !== false) {
                $ceiling->step($line);

                yield $line => $cells === [null] ? [''] : array_map(static fn (?string $cell): string => trim((string) $cell), $cells);
                // خليّةٌ من أسطرٍ تأخذ أسطرَها من الشاشة، فما بعدها يُعدّ بعدها
                foreach ($cells as $cell) $line += substr_count((string) $cell, "\n");
                $line++;
            }
        } finally {
            fclose($file);
        }
    }
}
