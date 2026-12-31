<?php

namespace App\Support\Connect\Shown;

use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Lineage\Differences;
use App\Support\Money\CurrencyCode;

/**
 * صفحةٌ جُرّبت، بكلماتٍ يقارنها الشخصُ بما يراه عند المزوّد. تُعرض مرّةً في جواب الطلب نفسِه: لا تُحفظ، ولا تُكتب في جلسة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/Preview.php (ما يُعرض منه وحده)
 */
final class TriedPage
{
    /**
     * @param  array<string, mixed>  $page  كما تعود من {@see \App\Support\Connect\Life\ShownPage}
     * @param  bool  $isShown  يقرأ الشخصُ مجالَ هذا النوع في شركة المصدر. وإلا قيلت له أعدادُها وحدَها
     * @return array<string, mixed>
     */
    public static function of(array $page, bool $isShown): array
    {
        $set = Datasets::get($page['dataset']);

        return [
            'dataset' => Words::dataset($set->key), 'came' => $page['came'], 'taken' => $page['taken'], 'goes_on' => $page['goes_on'], 'is_shown' => $isShown,
            'rows' => $isShown ? array_map(static fn (array $row): array => ['key' => $row['key'], 'is_gone' => $row['is_gone'], 'fields' => self::fields($set, $row['fields'])], $page['rows']) : [],
            'refused' => array_map(static fn (array $one): array => ['key' => $isShown ? $one['key'] : null, 'why' => Said::why($one['why']), 'field' => $one['field'] === null ? null : Words::field($one['field'])], $page['refused']), 'refused_all' => $page['refused_all'],
            'unknown' => array_map(static fn (int|string $word): string => Said::theirWord((string) $word), array_keys($page['unknown_words'])),
            'missing' => array_values(array_unique(array_map(Said::place(...), $page['missing']))), 'untold' => array_map(Words::field(...), $page['untold']),
        ];
    }

    /**
     * @param  list<array{field: string, type: string, value: mixed}>  $fields
     * @return list<array{name: string, value: string}> ما قيل منها
     */
    private static function fields(Dataset $set, array $fields): array
    {
        $row = array_column($fields, 'value', 'field');
        $said = [];
        foreach ($fields as ['field' => $field, 'type' => $type, 'value' => $value]) {
            // رقمُ الصفّ الذي داخل صفّ ليس من حقوله
            $its = $set->fields[$field] ?? null;
            if ($value === null || $value === [] || ($its === null && $type !== 'rows')) continue;
            $said[] = ['name' => $type === 'rows' ? Words::dataset($field) : Words::field($field), 'value' => match ($type) {
                'rows' => implode(' ◂ ', array_map(static fn (array $one): string => implode('، ', array_map(static fn (array $said): string => "{$said['name']}: {$said['value']}", self::fields($set->children[$field], $one))), $value)),
                // المبلغُ كما قيل بخاناته كلِّها: هنا يُقارن بما عند المزوّد
                'money' => trim($value.' '.CurrencyCode::label((string) ($row[Reads::currencyOf($its)] ?? ''))),
                'person' => 'شخص، يُحفظ ببصمة لا باسمه',
                'private' => 'نص من البنك، يُحفظ مغلقاً',
                default => (string) Differences::say($set, $its, $value, $row),
            }];
        }

        return $said;
    }
}
