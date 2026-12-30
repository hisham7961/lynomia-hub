<?php

namespace App\Support\Connect\Files\Kinds;

use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\TableFile;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;

/**
 * أنواعُ الجداول: ما جُهّز لما يحضره كثيرون، ونوعٌ لكلِّ نوعٍ من الحقائق، فلا ينتظر جدولٌ تجهيزاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Kinds/Kinds.php
 */
final class Kinds
{
    /** بمَ يُكتب كلُّ نوعِ حقلٍ في مثالٍ مخترع */
    private const EXAMPLES = ['money' => '125.50', 'day' => '2027-01-31', 'moment' => '2027-01-31 14:30', 'currency' => 'KWD', 'country' => 'KW', 'quantity' => '3', 'integer' => '3', 'decimal' => '1.5', 'rate' => '0.05', 'flag' => 'yes', 'person' => 'customer-77', 'list' => 'one, two'];

    /** @var array<string, Kind>|null */
    private static ?array $all = null;

    /** @var array<string, list<string>>|null */
    private static ?array $names = null;

    /** @var array<string, array<string, array<string, string>>>|null */
    private static ?array $words = null;

    /** @return array<string, Kind> */
    public static function all(): array
    {
        if (self::$all !== null) return self::$all;

        $all = [];
        foreach (require resource_path('connect/files.php') as $key => $told) {
            $children = array_map(static fn (array $one): array => ['dataset' => $one['dataset'], 'fixed' => $one['fixed'] ?? [], 'about' => $one['about'] ?? [], 'columns' => $one['columns']], $told['children'] ?? []);
            $all[$key] = new Kind($key, $told['dataset'], $told['source'], $told['key'] ?? null, $told['asks'] ?? [], $told['fixed'], $told['columns'], $told['needs'], $children, $told['sums'] ?? [], true);
        }
        foreach (Datasets::all() as $key => $dataset) $all[$key] = self::plain($dataset);

        return self::$all = $all;
    }

    public static function find(?string $key): ?Kind
    {
        return $key === null ? null : self::all()[$key] ?? null;
    }

    /** @return list<string> بمَ قد يُسمّى عمودُ هذا الحقل، كما تُقارن الأسماء */
    public static function names(string $field): array
    {
        self::$names ??= array_map(static fn (array $names): array => array_map(TableFile::plain(...), $names), require resource_path('connect/headings.php'));
        $own = [str_replace('_', ' ', $field), $field, ...($field === 'key' ? [] : array_map(static fn (string $language): string => Labels::field($field, $language), Labels::BOTH))];

        return array_values(array_unique([...array_map(TableFile::plain(...), $own), ...self::$names[$field] ?? []]));
    }

    /** @return array<string, string> كيف يقول الآخرون كلماتِ حقل، كما تُقارن الكلمات => كلمتُنا */
    public static function wordsOf(string $dataset, string $field): array
    {
        self::$words ??= array_map(static fn (array $fields): array => array_map(static function (array $ours): array {
            $all = [];
            foreach ($ours as $word => $theirs) $all += array_fill_keys(array_map(TableFile::plain(...), $theirs), $word);

            return $all;
        }, $fields), require resource_path('connect/words.php'));

        return self::$words[$dataset][$field] ?? [];
    }

    /** @return list<string> بمَ يسمّي النموذجُ رقمَ السطر، أو رقمَ المستند الذي ينتمي إليه */
    public static function numbers(bool $isOfALine): array
    {
        return array_map(static fn (string $language): string => TableFile::plain(Labels::number($isOfALine, $language)), Labels::BOTH);
    }

    private static function plain(Dataset $dataset): Kind
    {
        $columns = static fn (Dataset $one): array => array_map(self::example(...), array_filter($one->fields, static fn (Field $field): bool => $field->type !== 'map'));
        $children = [];
        foreach ($dataset->children as $name => $child) {
            $its = [];
            foreach ($columns($child) as $field => $example) {
                $its[$field] = [[...array_map(static fn (string $language): string => TableFile::plain(Labels::field($name . '.' . $field, $language)), Labels::BOTH), ...self::names($field)], $example];
            }
            $children[] = ['dataset' => $name, 'fixed' => [], 'columns' => $its];
        }
        $number = $children === [] && isset(Shape::NATURAL[$dataset->key]) ? null : ($children === [] ? 'line' : 'number');

        return new Kind($dataset->key, $dataset->key, 'table', $number, [], [], $columns($dataset), $dataset->required(), $children, [], false);
    }

    private static function example(Field $field): string
    {
        return match (true) {
            $field->type === 'one_of' => $field->words[0],
            isset(self::EXAMPLES[$field->type]) => self::EXAMPLES[$field->type],
            in_array($field->type, ['key', 'code'], true) => 'abc-1',
            default => 'Invented',
        };
    }
}
