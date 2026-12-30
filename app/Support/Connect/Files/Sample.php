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
     * الجدولُ كما هو لمن يقول ما تعنيه أعمدتُه. وعمودٌ لا يُقرأ منه شيءٌ أبداً فارغٌ هنا أيضاً.
     *
     * @return array{headings: list<string>, rows: list<list<string>>}|null
     */
    public function raw(ConnectImport $import): ?array
    {
        if (Format::isAStatement($import->format)) return null;

        return $this->opened($import, static function (string $path) use ($import): array {
            $headings = $import->found['headings'] ?? [];
            $never = array_flip($import->found['left_out'] ?? []);
            $rows = [];
            foreach (Format::reader($import->format, ['headings_at' => $import->found['headings_at'] ?? null, 'sheet' => $import->found['sheet'] ?? null])->rows($path) as $cells) {
                $rows[] = array_map(static fn (string $heading): string => isset($never[$heading]) ? '' : mb_substr(Unwelcome::without((string) ($cells[$heading] ?? '')), 0, self::CELL), $headings);
                if (count($rows) === self::RAW) break;
            }

            return ['headings' => $headings, 'rows' => $rows];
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
