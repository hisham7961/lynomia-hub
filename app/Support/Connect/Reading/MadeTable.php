<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Refused;
use Generator;
use Illuminate\Support\Arr;

/**
 * جدولُ تقريرٍ صنعه مزوّد: العناوينُ في سطره الأوّل، ثم صفٌّ في كلِّ مرّةٍ بأسمائها. لا تخمينَ لنوعٍ ولا لموضع العناوين.
 *
 * علامةُ اقتباسٍ ناقصةٌ أو زائدةٌ تزيح ما بعدها، فسطرٌ أطولُ من عناوينه أو خليّةٌ ابتلعت أسطراً ليست صفّاً: التقريرُ مقطوع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Table.php وbackend/app/Domain/Support/Tables/TableFile.php
 */
final class MadeTable
{
    /** ما زاد يُرفض كلُّه ولا يُقصّ. */
    public const MOST_ROWS = 250_000;

    public const MOST_SECONDS = 240;

    /** ما تحمله خليّةُ جدولٍ على الأكثر. */
    public const LONGEST_CELL = 32_767;

    private const SEPARATORS = [',', ';', "\t", '|'];

    public function __construct(private readonly string $path) {}

    /** @return list<string> */
    public function headings(): array
    {
        foreach ($this->lines() as $cells) return self::named($cells);

        throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
    }

    /** @return Generator<int, array<string, string>> */
    public function rows(): Generator
    {
        $headings = $this->headings();
        $this->isClosed();
        $wide = count($headings);
        $between = $this->separator();
        $ceiling = hrtime(true) + self::MOST_SECONDS * 1_000_000_000;
        $nth = 0;

        foreach ($this->lines() as $line => $cells) {
            if ($nth++ === 0) continue;
            if ($nth - 1 > self::MOST_ROWS || ($nth % 256 === 0 && hrtime(true) > $ceiling)) throw new Refused(Refused::NOT_AN_ANSWER, 'too_large');
            if (self::isCut($cells, $wide, $between)) throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');

            yield $line => array_combine($headings, array_slice(array_pad($cells, $wide, ''), 0, $wide));
        }
    }

    /** @return Generator<int, list<string>> كلُّ سطرٍ يقول شيئاً، برقمه */
    private function lines(): Generator
    {
        $file = fopen($this->path, 'rb');

        try {
            // علامةٌ تضعها بعضُ البرامج قبل أوّل كلمة، وليست منها
            fread($file, 3) === "\u{FEFF}" || rewind($file);
            $between = $this->separator();

            for ($line = 1; ($cells = fgetcsv($file, null, $between, '"', '')) !== false; $line++) {
                $cells = array_map(static fn (?string $cell): string => trim((string) $cell), $cells);
                $said = implode('', $cells);

                if ($said === '') continue;
                if (! mb_check_encoding($said, 'UTF-8') || Arr::some($cells, static fn (string $cell): bool => strlen($cell) > self::LONGEST_CELL)) throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');

                yield $line => $cells;
            }
        } finally {
            fclose($file);
        }
    }

    /** ما يفصل الأعمدة، من أوّل سطرٍ فيه. وعلامةٌ داخل اقتباسٍ جزءٌ من اسم */
    private function separator(): string
    {
        $file = fopen($this->path, 'rb');
        $names = (string) preg_replace('/"[^"]*"/', '', (string) fgets($file, 65_536));
        fclose($file);
        $counts = array_map(static fn (string $one): int => substr_count($names, $one), self::SEPARATORS);

        return self::SEPARATORS[(int) array_search(max($counts), $counts, true)];
    }

    /** علامةُ اقتباسٍ لا تُغلق تأخذ كلَّ ما بعدها خليّةً واحدة، ولا يُفتقد منها سطر */
    private function isClosed(): void
    {
        $file = fopen($this->path, 'rb');
        $between = preg_quote($this->separator(), '/');
        $isOpen = false;

        try {
            while (($said = fgets($file)) !== false) {
                if ($isOpen) {
                    if (preg_match('/^(?:[^"]|"")*+"/', $said, $its) !== 1) continue;
                    [$said, $isOpen] = ['x' . substr($said, strlen($its[0])), false];
                }

                // لا يفتحها إلا ما في أوّل خليّة. وما كان وسطَ كلمةٍ حرفٌ منها
                $said = (string) preg_replace('/(^|' . $between . ')[ \t]*"(?:[^"]|"")*+"/', '$1', $said);
                $isOpen = preg_match('/(?:^|' . $between . ')[ \t]*"/', $said) === 1;
            }
        } finally {
            fclose($file);
        }

        if ($isOpen) throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
    }

    /** @param  list<string>  $cells */
    private static function isCut(array $cells, int $wide, string $between): bool
    {
        if (count($cells) > $wide && implode('', array_slice($cells, $wide)) !== '') return true;

        $isALine = static fn (string $said): bool => $wide > 1 && substr_count($said, $between) >= max(1, $wide - 2);

        return Arr::some($cells, static fn (string $cell): bool => str_contains($cell, "\n") && Arr::some(array_slice(explode("\n", $cell), 1), $isALine));
    }

    /**
     * عمودان باسمٍ واحدٍ عمودان، وما لا اسمَ له يُسمّى بموضعه.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    private static function named(array $cells): array
    {
        $names = [];
        while ($cells !== [] && end($cells) === '') array_pop($cells);

        foreach ($cells as $at => $cell) {
            $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $cell)), 0, 120) ?: 'column ' . ($at + 1);
            for ($again = 2, $tried = $name; in_array($tried, $names, true); $again++) $tried = "{$name} ({$again})";
            $names[] = $tried;
        }

        return $names;
    }
}
