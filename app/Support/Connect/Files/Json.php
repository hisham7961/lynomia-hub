<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Contracts\ReadsAFile;
use Generator;
use JsonException;

/**
 * قائمةُ صفوفٍ بـJSON: قائمةٌ وحدَها، أو قائمةٌ واحدةٌ تحت اسم، أو صفٌّ في كلِّ سطر. يُقرأ كلُّ صفٍّ وحدَه. وما كان داخل شيءٍ
 * آخرَ يُسمّى بالاسمين وبينهما نقطة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Json.php
 */
final class Json implements ReadsAFile
{
    /** كم صفّاً تُجمع منه الأسماء: صفٌّ لا يقول شيئاً عن حقلٍ لا يذكره */
    private const NAMED_BY = 200;

    /** @return list<string> أسماءُ الأعمدة، بترتيب ظهورها */
    public function headings(string $path): array
    {
        [$names, $looked] = [[], 0];
        foreach ($this->rows($path) as $row) {
            $names += array_fill_keys(array_keys($row), true);
            if (++$looked >= self::NAMED_BY) break;
        }

        return $names === [] ? throw new FileRefused(FileRefused::NOTHING_IN_IT) : array_map(strval(...), array_keys($names));
    }

    /** @return Generator<int, array<string, string>> */
    public function rows(string $path): Generator
    {
        $text = (string) file_get_contents($path);
        $ceiling = new Ceiling;
        $begins = self::listIn($text);
        $at = $begins ?? 0;
        $line = 1 + substr_count($text, "\n", 0, $at);
        // ملفٌّ كلُّه سطرٌ واحدٌ لا يدلّ سطرُه على صفّ: يُعدّ الصفّ
        $isOneLine = ! str_contains(rtrim($text), "\n");
        $nth = 0;

        while (true) {
            $skipped = strspn($text, " \t\r\n,", $at);
            $line += substr_count($text, "\n", $at, $skipped);
            $at += $skipped;
            $next = $text[$at] ?? null;

            if ($next === null) return $begins === null ? null : throw new FileRefused(FileRefused::CUT_OFF, $line);
            if ($next === ']' && $begins !== null) {
                self::nothingLost(substr($text, $at + 1), $line);

                return null;
            }
            if ($next !== '{') throw new FileRefused(FileRefused::BROKEN, $line);

            $ends = self::endOf($text, $at, $line);
            $one = substr($text, $at, $ends - $at);
            $ceiling->row($line);

            try {
                $read = json_decode($one, true, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException $broken) {
                throw new FileRefused($broken->getCode() === JSON_ERROR_DEPTH ? FileRefused::TOO_DEEP : FileRefused::BROKEN, $line, $broken);
            }

            yield $isOneLine ? ++$nth : $line => $this->flat($read, $line);

            $line += substr_count($one, "\n");
            $at = $ends;
        }
    }

    /** أين تبدأ الصفوف، أو null حيث يتبع بعضُها بعضاً بلا قائمةٍ حولها */
    private static function listIn(string $text): ?int
    {
        if (preg_match('/^\s*\[/', $text, $found) === 1) return strlen($found[0]);

        // شيءٌ واحدٌ فيه قائمةٌ واحدةٌ يقول اسمُها ما هي. وشيءٌ آخرُ قبلها يُترك، وقائمةٌ قبلها لا
        return preg_match('/^\s*\{(?:\s*"[^"\\\\]{1,80}"\s*:\s*(?:"(?:[^"\\\\]|\\\\.){0,500}"|-?[\d.eE+-]+|true|false|null)\s*,)*\s*"[^"\\\\]{1,80}"\s*:\s*\[(?=\s*[{\]])/', $text, $found) === 1
            && preg_match('/^\s*\{[^\n]*\}\s*\n\s*\{/', $text) !== 1 ? strlen($found[0]) : null;
    }

    /** ما بعد القائمة قد يقول كم فيها، ولا يحمل صفوفاً أخرى */
    private static function nothingLost(string $rest, int $line): void
    {
        if (preg_match('/[\[{]/', (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $rest)) === 1) throw new FileRefused(FileRefused::BROKEN, $line);
    }

    private static function endOf(string $text, int $at, int $line): int
    {
        [$deep, $from, $length] = [0, $at, strlen($text)];
        while ($at < $length) {
            $at += strcspn($text, '{}"', $at);
            $met = $text[$at] ?? '';
            if ($met === '"') {
                // إلى آخر النصّ، وما بعد شرطةٍ مائلةٍ حرفٌ منه
                for ($at++; $at < $length; $at += 2) {
                    $at += strcspn($text, '"\\', $at);
                    if (($text[$at] ?? '"') === '"') break;
                }
            } elseif ($met === '{') {
                $deep++;
            } elseif ($met === '}' && --$deep === 0) {
                return $at + 1;
            }
            $at++;
            if ($at - $from > 16 * Ceiling::LONGEST_CELL) throw new FileRefused(FileRefused::CELL_TOO_LONG, $line);
        }

        throw new FileRefused(FileRefused::CUT_OFF, $line);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private function flat(array $row, int $line, string $before = ''): array
    {
        $flat = [];
        foreach ($row as $name => $value) {
            $flat += match (true) {
                is_array($value) && $value !== [] && ! array_is_list($value) => $this->flat($value, $line, $before . $name . '.'),
                // قائمةٌ داخل صفٍّ ليست خليّة: عمودٌ لا يؤخذ منه شيء
                is_array($value), $value === null => [$before . $name => ''],
                is_bool($value) => [$before . $name => $value ? 'true' : 'false'],
                is_string($value) => [$before . $name => trim($value)],
                is_float($value) => [$before . $name => Workbook::figure($value)],
                default => [$before . $name => (string) json_encode($value)],
            };
            if (count($flat) > Ceiling::MOST_COLUMNS) throw new FileRefused(FileRefused::TOO_MANY_COLUMNS, $line);
        }

        return $flat;
    }
}
