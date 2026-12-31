<?php

namespace App\Support\Fabric\Datasets;

/**
 * أسماءُ الأنواع والحقول والكلمات بالعربية، وسببُ ردِّ الصفّ. للشاشات كلِّها، فلا يُسمّى الشيءُ اسمين.
 *
 * النصُّ في `resources/data/fabric_words.php`، و`EveryDatasetHasItsTableTest` يُسقط ما نقص منه وما زاد.
 */
final class Words
{
    /** @var array<string, mixed>|null */
    private static ?array $all = null;

    /** نوعٌ أو تابعُه */
    public static function dataset(string $key): string
    {
        return self::all()['datasets'][$key] ?? $key;
    }

    public static function field(string $key): string
    {
        return self::all()['fields'][$key] ?? self::all()['row'][$key] ?? $key;
    }

    /** إحدى كلمات حقلٍ، بمعناها في هذا النوع */
    public static function word(string $dataset, string $field, ?string $word): string
    {
        return $word === null ? '' : self::all()['of'][$dataset][$field][$word] ?? self::all()['words'][$word] ?? $word;
    }

    /** أين يُعرف الشيءُ برقمٍ آخر */
    public static function elsewhere(string $where): string
    {
        return self::all()['elsewhere'][$where] ?? $where;
    }

    /** لماذا رُدّ صفّ (`Broken::REASONS`) */
    public static function refused(string $why): string
    {
        return self::all()['refused'][$why] ?? $why;
    }

    public static function nobody(): string
    {
        return self::all()['nobody_by_this'];
    }

    /** @return array<string, mixed> */
    private static function all(): array
    {
        return self::$all ??= require resource_path('data/fabric_words.php');
    }
}
