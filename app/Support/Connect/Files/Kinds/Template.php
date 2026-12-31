<?php

namespace App\Support\Connect\Files\Kinds;

use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use Illuminate\Support\Arr;

/**
 * جدولٌ فارغٌ من نوعٍ واحدٍ يُملأ: أسماءُ أعمدته بلغة من يطلبه، وسطرٌ مخترعٌ يُري كيف يُكتب كلٌّ منها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Kinds/Template.php
 */
final class Template
{
    /** @return list<list<string>> أسماءُ الأعمدة، ثمّ سطرُ المثال */
    public static function of(Kind $kind, string $language): array
    {
        [$names, $example] = [[], []];
        if ($kind->number !== null) [$names[], $example[]] = [Labels::number($kind->number === 'line', $language), 'ABC-1'];

        foreach ($kind->columns as $field => $shows) [$names[], $example[]] = [Labels::field($field, $language), $shows];

        foreach ($kind->children as $child) {
            foreach ($child['columns'] as $field => $of) {
                // المجهّزُ يقول بنفسه كيف يُسمّى عمودُه: أوّلُ اسمٍ عربيٍّ يلي الإنجليزيّة
                $name = $kind->isPrepared ? self::called($of[0], $language) : Labels::field($child['dataset'] . '.' . $field, $language);
                if (! in_array($name, $names, true)) [$names[], $example[]] = [$name, $of[1]];
            }
        }

        return [$names, $example];
    }

    /**
     * حقولُ النوع لمن يقول أيُّ عمودٍ يحملها، ومعها حقولُ توابعه.
     *
     * @return list<array{key: string, name: string, type: string, is_required: bool, words: array<string, string>}>
     */
    public static function fields(Kind $kind): array
    {
        $dataset = Datasets::get($kind->dataset);
        $told = [];
        foreach (['' => $dataset] + $dataset->children as $name => $one) {
            $before = $name === '' ? '' : $name . '.';
            foreach ($one->fields as $key => $field) {
                if ($field->type === 'map') continue;
                $told[] = ['key' => $before . $key, 'name' => Labels::field($before . $key), 'type' => $field->type, 'is_required' => $field->isRequired && $field->type !== 'currency', 'words' => self::words($one->key, $field)];
            }
        }

        return $told;
    }

    /** @return array<string, string> كلماتُ الحقل بالعربية */
    public static function words(string $dataset, Field $field): array
    {
        $told = [];
        foreach ($field->words as $word) $told[$word] = Labels::word($dataset, $field->key, $word);

        return $told;
    }

    /** @param  list<string>  $names */
    private static function called(array $names, string $language): string
    {
        return (string) Arr::first($names, static fn (string $name): bool => (preg_match('/\p{Arabic}/u', $name) === 1) === ($language === Labels::ARABIC), $names[0]);
    }
}
