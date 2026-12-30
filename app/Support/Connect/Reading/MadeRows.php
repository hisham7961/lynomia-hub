<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Made;
use Generator;
use Illuminate\Support\Arr;
use JsonException;

/**
 * صفوفُ تقريرٍ صُنع، واحداً بعد واحدٍ من ملفّه. هو المطلوبُ حين تكون له الأعمدةُ والأيّام. وما تحت يومه الأخير من مجموعٍ
 * أو سطرٍ للمزوّد ليس صفّاً حيث يقول البيانُ بماذا يبدأ؛ وأيُّ سطرٍ آخرَ بلا يومٍ قد يكون يوماً بشكلٍ آخر، فلا يؤخذ منه
 * شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/MadeRows.php
 */
final readonly class MadeRows
{
    private const PIECE = 65_536;

    public function __construct(private Made $made, private string $path, private ?string $from, private ?string $to) {}

    /**
     * يمرّ عليه مرّةً إلى آخره.
     *
     * @throws Refused حيث ليس المطلوبَ كلُّه
     */
    public function isWhole(): void
    {
        foreach ($this->rows() as $row) {
            // تؤخذ واحداً واحداً؛ وعيبُ أيٍّ منها يُقال وهي تأتي.
        }
    }

    /** @return Generator<int, list<array{0: array<string, mixed>, 1: list<mixed>}>> جزءٌ واحدٌ على الأقلّ، وقد يكون فارغاً */
    public function inParts(int $size, int $done): Generator
    {
        $part = [];
        $nth = 0;

        foreach ($this->rows() as $row) {
            if ($nth++ < $done) {
                continue;
            }

            $part[] = [$row, []];

            if (count($part) === $size) {
                yield $part;
                $part = [];
            }
        }

        yield $part;
    }

    /** @return Generator<int, array<string, mixed>> */
    private function rows(): Generator
    {
        $isOver = false;

        foreach ($this->made->as === 'csv' ? $this->table() : $this->things() as $row) {
            array_diff($this->made->columns, array_map(strval(...), array_keys($row))) === [] || throw new Refused(Refused::NOT_AN_ANSWER, 'other_columns');

            if ($this->made->day === null) {
                yield $row;

                continue;
            }

            $day = $row[$this->made->day];

            if (! is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
                $isOver = is_string($day) && Arr::some($this->made->below, static fn (string $begins): bool => str_starts_with($day, $begins))
                    ? true : throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');

                continue;
            }

            // صفٌّ بعد المجاميع من جدولٍ آخر.
            $isOver && throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');

            if (($this->from !== null && $day < $this->from) || ($this->to !== null && $day > $this->to)) {
                throw new Refused(Refused::NOT_AN_ANSWER, 'other_days');
            }

            yield $row;
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function table(): Generator
    {
        $table = new MadeTable($this->path);
        // بلا صفٍّ تحتها لا يقول إنّه هذا التقريرُ إلا العناوين.
        array_diff($this->made->columns, $table->headings()) === [] || throw new Refused(Refused::NOT_AN_ANSWER, 'other_columns');

        yield from $table->rows();
    }

    /**
     * شيءٌ في كلِّ سطر، أو قائمةٌ منها. يُقرأ قطعةً قطعة، لأنّ قائمةَ حسابٍ كاملٍ طويلة.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function things(): Generator
    {
        $file = fopen($this->path, 'rb');
        $until = hrtime(true) + MadeTable::MOST_SECONDS * 1_000_000_000;
        // أين بدأ الشيءُ الذي يُقرأ، وكم عمقُه، وهل نصٌّ مفتوح.
        [$text, $at, $deep, $begins, $isText, $isList, $isClosed, $nth] = ['', 0, 0, 0, false, null, false, 0];

        try {
            while (true) {
                $more = (string) fread($file, self::PIECE);
                $text .= $more;
                $long = strlen($text);

                while ($at < $long) {
                    if ($isText) {
                        $at += strcspn($text, '"\\', $at);

                        if ($at >= $long || ($text[$at] === '\\' && $at + 1 >= $long)) {
                            break;
                        }

                        $isText = $text[$at] === '\\';
                        $at += $isText ? 2 : 1;

                        continue;
                    }

                    if ($deep === 0) {
                        $at += strspn($text, $isList === false ? " \t\r\n" : " \t\r\n,", $at);
                        $next = $text[$at] ?? null;

                        if ($next === null) {
                            break;
                        }

                        if ($next === '[' && $isList === null) {
                            $isList = true;
                            $at++;

                            continue;
                        }

                        if ($next === ']' && $isList === true && ! $isClosed) {
                            $isClosed = true;
                            $at++;

                            continue;
                        }

                        $next === '{' && ! $isClosed || throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
                        $isList ??= false;
                        [$begins, $deep] = [$at, 1];
                        $at++;

                        continue;
                    }

                    $at += strcspn($text, '{}"', $at);

                    if ($at >= $long) {
                        break;
                    }

                    $isText = $text[$at] === '"';
                    $deep += ['{' => 1, '}' => -1, '"' => 0][$text[$at]];
                    $at++;

                    if ($deep === 0) {
                        (++$nth > MadeTable::MOST_ROWS || ($nth % 256 === 0 && hrtime(true) > $until)) && throw new Refused(Refused::NOT_AN_ANSWER, 'too_large');

                        yield $nth => self::told(substr($text, $begins, $at - $begins));
                    }
                }

                // لا يُحفظ إلا ما زال يُقرأ.
                $cut = $deep === 0 ? min($at, $long) : $begins;
                [$text, $at, $begins] = [substr($text, $cut), $at - $cut, 0];
                strlen($text) > 16 * MadeTable::LONGEST_CELL && throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');

                if ($more === '' && feof($file)) {
                    break;
                }
            }
        } finally {
            fclose($file);
        }

        // «لا شيءَ أصلاً» غيرُ قائمةٍ بلا شيء، وغيرُ تقريرٍ بلا عنوان.
        $isList === null && throw new Refused(Refused::NOT_AN_ANSWER, 'empty');
        $deep === 0 && ($isList !== true || $isClosed) || throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');
    }

    /** @return array<string, mixed> */
    private static function told(string $one): array
    {
        try {
            return (array) Exact::json($one);
        } catch (JsonException) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');
        }
    }
}
