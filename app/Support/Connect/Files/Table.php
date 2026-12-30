<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Contracts\ReadsAFile;
use Generator;
use Illuminate\Support\Arr;

/**
 * جدولٌ بعناوينه كيفما حُفظ: صفٌّ في كلِّ مرّة، وكلُّ خليّةٍ باسم عمودها.
 *
 * تضع البنوكُ والمنصّاتُ فوق الجدول عنواناً وحساباً وأيّاماً. فسطرُ العناوين أوّلُ سطرٍ بعرض الجدول ولا يحمل إلا كلمات،
 * ومن رأى أنّ المقصودَ غيرُه يقول أيُّها هو.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/{Table,Csv,Xlsx}.php
 */
final readonly class Table implements ReadsAFile
{
    private const LOOKED_AT = 60;

    /** تحت هذا الاسم يقول السطرُ ما عيبُه كلِّه. ولا عمودَ يُسمّى به */
    public const WRONG = "\0wrong";

    /**
     * @param  ?int  $headingsAt  سطرُ العناوين كما قاله شخص
     * @param  ?int  $sheet  والورقةُ كما قالها، من واحد
     */
    public function __construct(private string $format, private ?int $headingsAt = null, private ?int $sheet = null) {}

    /** @return array{line: int, sheet: int, headings: list<string>} */
    public function headings(string $path): array
    {
        [$looked, $sheet] = [[], $this->sheet];

        foreach ($this->read($path) as $row) {
            if ($this->sheet === null && $sheet !== null && $row['sheet'] !== $sheet && count($looked) > 1) break;
            if ($this->sheet !== null && $row['sheet'] !== $this->sheet) continue;

            // ورقةٌ بسطرٍ واحدٍ غلاف، والجدولُ في التي تليها
            $looked = $sheet === $row['sheet'] ? $looked : [];
            $sheet = $row['sheet'];
            $looked[] = $row;
            if ($this->headingsAt === null ? count($looked) >= self::LOOKED_AT : $row['line'] >= $this->headingsAt) break;
        }
        if ($looked === []) throw new FileRefused(FileRefused::EMPTY);

        $found = $this->headingsAt === null ? self::widestOfWords($looked) : Arr::first($looked, fn (array $row): bool => $row['line'] === $this->headingsAt);

        return $found === null ? throw new FileRefused(FileRefused::NO_HEADINGS) : ['line' => $found['line'], 'sheet' => $found['sheet'], 'headings' => self::named($found['cells'])];
    }

    /** @return Generator<int, array<string, string>> */
    public function rows(string $path): Generator
    {
        ['line' => $at, 'sheet' => $sheet, 'headings' => $headings] = $this->headings($path);
        $ceiling = new Ceiling;
        $isText = $this->format === Format::CSV;
        if ($isText) self::isClosed($path);
        $between = $isText ? TableFile::separator($path) : '';
        $wide = count($headings);

        foreach ($this->read($path) as $row) {
            // ما بعد الورقة لا يُقرأ
            if ($row['sheet'] > $sheet) break;
            if ($row['sheet'] !== $sheet || $row['line'] <= $at) continue;
            $ceiling->row($row['line']);
            $cells = $row['cells'];

            // ما يقف بجانب الجدول بلا اسمٍ ليس من عمود
            $named = array_combine($headings, count($cells) === $wide ? $cells : array_slice(array_pad($cells, $wide, ''), 0, $wide));
            $wrong = $isText ? self::wrongWith($cells, $wide, $between) : null;

            yield $row['line'] => $wrong === null ? $named : [...$named, self::WRONG => $wrong];
        }
    }

    /**
     * الأوراقُ الأخرى التي في كلٍّ منها جدول. ولا شيءَ حيث قال شخصٌ أيُّ ورقةٍ هي.
     *
     * @return list<int> من واحد
     */
    public function otherSheets(string $path, int $chosen): array
    {
        $rows = [];
        foreach ($this->sheet !== null ? [] : $this->read($path) as $row) {
            if ($row['sheet'] !== $chosen && count(array_filter($row['cells'], static fn (string $cell): bool => $cell !== '')) > 1) $rows[$row['sheet']] = ($rows[$row['sheet']] ?? 0) + 1;
        }

        return array_keys(array_filter($rows, static fn (int $many): bool => $many > 1));
    }

    /**
     * في النصّ علامةٌ ناقصةٌ أو زائدةٌ تزيح ما بعدها. فسطرٌ خلاياه أكثرُ من الأعمدة قُصّ في وسط خليّة، وخليّةٌ فيها أسطرٌ
     * كاملةٌ ابتلعتها.
     *
     * @param  list<string>  $cells
     */
    private static function wrongWith(array $cells, int $wide, string $between): ?string
    {
        if (count($cells) > $wide && implode('', array_slice($cells, $wide)) !== '') return 'more_cells_than_columns';
        if (! str_contains(implode('', $cells), "\n")) return null;

        $isALine = static fn (string $said): bool => $wide > 1 && substr_count($said, $between) >= max(1, $wide - 2);

        return Arr::some($cells, static fn (string $cell): bool => str_contains($cell, "\n") && Arr::some(array_slice(explode("\n", $cell), 1), $isALine)) ? 'lines_run_together' : null;
    }

    /**
     * علامةُ اقتباسٍ لا تُغلق تأخذ كلَّ ما بعدها خليّةً واحدة، ولا يُفتقد منها سطر.
     *
     * @throws FileRefused
     */
    private static function isClosed(string $path): void
    {
        $file = @fopen($path, 'rb');
        if ($file === false) return;

        try {
            $marks = 0;
            while (! feof($file)) $marks += substr_count((string) fread($file, 1024 * 1024), '"');
            if ($marks === 0) return;

            rewind($file);
            $between = preg_quote(TableFile::separator($path), '/');
            [$line, $openSince] = [0, null];
            while (($said = fgets($file)) !== false) {
                $line++;
                if ($openSince !== null) {
                    if (preg_match('/^(?:[^"]|"")*+"/', $said, $its) !== 1) continue;
                    [$said, $openSince] = ['x' . substr($said, strlen($its[0])), null];
                }
                // لا يفتحها إلا ما في أوّل خليّة. وما كان وسطَ كلمةٍ حرفٌ منها
                $said = (string) preg_replace('/(^|' . $between . ')[ \t]*"(?:[^"]|"")*+"/', '$1', $said);
                if (preg_match('/(?:^|' . $between . ')[ \t]*"/', $said) === 1) $openSince = $line;
            }
            if ($openSince !== null) throw new FileRefused(FileRefused::QUOTE_LEFT_OPEN, $openSince);
        } finally {
            fclose($file);
        }
    }

    /** @return Generator<int, array{sheet: int, line: int, cells: list<string>}> */
    private function read(string $path): Generator
    {
        foreach (TableFile::rows($path, $this->format) as $row) {
            if (count($row['cells']) > Ceiling::MOST_COLUMNS) throw new FileRefused(FileRefused::TOO_MANY_COLUMNS, $row['line']);
            // علامةُ اقتباسٍ لا تُغلق تجعل ما بعدها كلَّه خليّة
            foreach ($row['cells'] as $cell) if (strlen($cell) > Ceiling::LONGEST_CELL) throw new FileRefused(FileRefused::CELL_TOO_LONG, $row['line']);

            yield $row;
        }
    }

    /**
     * @param  list<array{sheet: int, line: int, cells: list<string>}>  $rows
     * @return ?array{sheet: int, line: int, cells: list<string>}
     */
    private static function widestOfWords(array $rows): ?array
    {
        $isSaid = static fn (string $cell): bool => $cell !== '';
        $wide = max(array_map(static fn (array $row): int => count(array_filter($row['cells'], $isSaid)), $rows));

        return Arr::first($rows, static function (array $row) use ($wide, $isSaid): bool {
            $said = array_filter($row['cells'], $isSaid);

            return count($said) >= 2 && count($said) * 10 >= $wide * 6
                && Arr::every($said, static fn (string $cell): bool => preg_match('/\p{L}/u', $cell) === 1 && preg_match('/^[\d.,:\/\s-]+(?:AM|PM|[A-Z]{3})?$/u', $cell) !== 1);
        });
    }

    /**
     * عمودان باسمٍ واحدٍ عمودان، وما لا اسمَ له يُسمّى بموضعه.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    private static function named(array $cells): array
    {
        while ($cells !== [] && end($cells) === '') array_pop($cells);

        $names = [];
        foreach ($cells as $at => $cell) {
            $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $cell)), 0, 120) ?: 'عمود ' . ($at + 1);
            for ($again = 2, $tried = $name; in_array($tried, $names, true); $again++) $tried = "{$name} ({$again})";
            $names[] = $tried;
        }

        return $names;
    }
}
