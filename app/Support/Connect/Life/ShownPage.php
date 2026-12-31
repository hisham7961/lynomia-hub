<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Intake\Broken;
use App\Support\Fabric\Intake\Reads;
use Carbon\CarbonImmutable;

/**
 * صفحةٌ جاءت من حسابٍ كما كانت لتدخل: أوّلُ صفوفها، وما رُدّ منها ولماذا، وما لم يحمله صفّ. تُعرض ولا تُحفظ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/Preview.php (ما يُعرض منه وحده)
 */
final readonly class ShownPage
{
    public const ROWS = 5;

    private const REFUSED = 50;

    public function __construct(private Reads $reads) {}

    /** @return array{dataset: string, came: int, taken: int, rows: list<array<string, mixed>>, refused: list<array{key: ?string, why: string, field: ?string}>, refused_all: int, unknown_words: array<string, int>, missing: list<string>, untold: list<string>, goes_on: bool} */
    public function of(Manifest $manifest, string $dataset, Page $page, ConnectSource $source): array
    {
        $its = $manifest->dataset($dataset);
        $set = $its->dataset();
        [$rows, $refused] = [[], $page->refused];

        foreach ($page->rows as $row) {
            try {
                // بالصرامة التي يدخل بها، فهناك يسقط آخرُ ما يسقط
                $told = $this->reads->row($set, $row, SourceScope::of($source), CarbonImmutable::now('UTC'));
                $rows[] = ['key' => $told->key, 'at' => $told->at, 'is_gone' => $told->isGone, 'fields' => self::shown($set, $told->body)];
            } catch (Broken $broken) {
                $refused[] = ['key' => $row->key, 'why' => $broken->why, 'field' => $broken->field];
            }
        }

        return [
            'dataset' => $dataset, 'came' => count($rows) + count($refused), 'taken' => count($rows), 'rows' => array_slice($rows, 0, self::ROWS),
            'refused' => array_map(static fn (array $one): array => ['key' => $one['key'], 'why' => $one['why'], 'field' => $one['field'] ?? null], array_slice($refused, 0, self::REFUSED)), 'refused_all' => count($refused),
            // مسمّىً في البيان وليس في صفّ: هكذا يبدو موضعٌ كُتب خطأ
            'unknown_words' => $page->unknownWords, 'missing' => $page->missing, 'untold' => $its->untold(), 'goes_on' => ! $page->isLast,
        ];
    }

    /**
     * ما في كلِّ حقلٍ كما كان ليقوم هنا. والشخصُ علامةٌ من الأصل، وكلامُ البنك يبقى مغلقاً.
     *
     * @param  array<string, mixed>  $body
     * @return list<array{field: string, type: string, value: mixed}>
     */
    private static function shown(Dataset $set, array $body): array
    {
        $shown = [];
        foreach ($body as $field => $value) {
            $type = isset($set->children[$field]) ? 'rows' : ($set->fields[$field]->type ?? 'text');
            $shown[] = ['field' => (string) $field, 'type' => $type, 'value' => match (true) {
                $type === 'rows' => array_map(static fn (array $one): array => self::shown($set->children[$field], $one), array_slice((array) $value, 0, 3)),
                $value === null => null,
                in_array($type, ['person', 'private'], true) => true,
                default => $value,
            }];
        }

        return $shown;
    }
}
