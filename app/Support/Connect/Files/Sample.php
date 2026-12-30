<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Fabric\Datasets\Datasets;
use Closure;

/**
 * أوّلُ أسطر الملفّ كما ستدخل، تُقرأ من جديدٍ كلّما عُرضت: لا يُحفظ منها شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Sample.php
 */
final readonly class Sample
{
    private const ROWS = 20;

    private const RAW = 8;

    private const CELL = 80;

    /** في كذا سطرٍ تُجمع كلماتُ كلِّ عمود، وكذا منها، وما تحمله الكلمة */
    private const LOOKED_AT = 500;

    private const WORDS = 60;

    private const WORD = 120;

    public function __construct(private ForAWhile $files, private Readings $readings) {}

    /**
     * @param  bool  $withDetails  أيجوز لمن ينظر أن يقرأ ما كتبه البنكُ بجانب حركة
     * @return array{columns: list<string>, rows: list<array{line: int, values: array<string, ?string>}>}|null null حيث ذهب الملفُّ أو لا يُقرأ بعد
     */
    public function of(ConnectImport $import, bool $withDetails): ?array
    {
        $source = $import->source;
        if ($import->dataset === null || $source === null || (! Format::isAStatement($import->format) && $import->mapping === null)) return null;

        return $this->opened($import, function (string $path) use ($import, $source, $withDetails): array {
            $fields = Datasets::get((string) $import->dataset)->fields;
            $rows = $columns = [];
            foreach ($this->readings->of($import, $source, $path, $import->mapping === null ? null : Shape::of($import->mapping->body))->rows() as $found) {
                if ($found->row === null || $found->dataset !== $import->dataset || $found->row->isGone) continue;

                $values = [];
                foreach ($found->row->values as $field => $value) {
                    if ($value === null) continue;
                    // الشخصُ بصمةٌ هنا أصلاً، وكلامُ البنك لمن يجوز له أن يقرأه
                    $values[$field] = match (true) {
                        $fields[$field]->isAboutAPerson() || ($fields[$field]->type === 'private' && ! $withDetails) => null,
                        is_bool($value) => $value ? '1' : '0',
                        is_array($value) => mb_substr(implode('، ', $value), 0, self::CELL),
                        default => mb_substr((string) $value, 0, self::CELL),
                    };
                    $columns[$field] = true;
                }
                $rows[] = ['line' => $found->line, 'values' => $values];
                if (count($rows) === self::ROWS) break;
            }

            return ['columns' => array_values(array_intersect(array_keys($fields), array_keys($columns))), 'rows' => $rows];
        });
    }

    /**
     * الجدولُ كما هو لمن يقول ما تعنيه أعمدتُه: أوّلُ أسطره، وما يقف في كلِّ عمودٍ من كلماتٍ ليُقال معناها. وعمودٌ لا يُقرأ منه شيءٌ
     * أبداً فارغٌ هنا أيضاً.
     *
     * @return array{headings: list<string>, rows: list<list<string>>, words: array<string, list<string>>}|null
     */
    public function raw(ConnectImport $import): ?array
    {
        if (Format::isAStatement($import->format)) return null;

        return $this->opened($import, static function (string $path) use ($import): array {
            $headings = $import->found['headings'] ?? [];
            $open = array_diff($headings, $import->found['left_out'] ?? []);
            $rows = $words = [];
            $many = 0;
            foreach (Format::reader($import->format, $import->found)->rows($path) as $cells) {
                $its = array_fill_keys($headings, '');
                foreach ($open as $heading) {
                    $its[$heading] = Unwelcome::without((string) ($cells[$heading] ?? ''));
                    if ($its[$heading] !== '' && count($words[$heading] ?? []) < self::WORDS) $words[$heading][mb_substr($its[$heading], 0, self::WORD)] = true;
                }
                if ($many < self::RAW) $rows[] = array_map(static fn (string $cell): string => mb_substr($cell, 0, self::CELL), array_values($its));
                if (++$many === self::LOOKED_AT) break;
            }

            return ['headings' => $headings, 'rows' => $rows, 'words' => array_map(static fn (array $one): array => array_map(strval(...), array_keys($one)), $words)];
        });
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $work
     * @return T|null
     */
    private function opened(ConnectImport $import, Closure $work): mixed
    {
        if (! in_array($import->state, [ConnectImport::LOOKED, ConnectImport::STOPPED], true) || $import->file_path === null) return null;

        try {
            return $this->files->open($import, $work);
        } catch (FileRefused) {
            return null;
        }
    }
}
