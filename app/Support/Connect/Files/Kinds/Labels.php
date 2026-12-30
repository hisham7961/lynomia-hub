<?php

namespace App\Support\Connect\Files\Kinds;

use App\Support\Fabric\Datasets\Words;

/**
 * اسمُ النوع والحقل والكلمة بإحدى اللغتين، كما يقف في جدول. العربيّةُ من `Fabric\Datasets\Words`، وهي وحدَها ما يُعرض.
 *
 * الأصل: premier-dash bcbd06372 backend/lang/{ar,en}/enterprise_facts.php
 */
final class Labels
{
    public const ARABIC = 'ar';

    public const ENGLISH = 'en';

    public const BOTH = [self::ENGLISH, self::ARABIC];

    /** ما يسمّي به النموذجُ رقمَ السطر، ورقمَ المستند كلِّه */
    private const NUMBERS = ['line' => ['en' => 'Number of the line', 'ar' => 'رقم السطر'], 'number' => ['en' => 'Number of the whole', 'ar' => 'رقم المستند كله']];

    /** @var array<string, array<string, string>>|null */
    private static ?array $english = null;

    public static function dataset(string $key, string $language = self::ARABIC): string
    {
        return $language === self::ARABIC ? Words::dataset($key) : self::english()['datasets'][$key] ?? $key;
    }

    /** الحقل، وقبله ما ينتمي إليه حيث كان تابعاً (`supply_lines.total`). و`key` رقمُ المستند */
    public static function field(string $field, string $language = self::ARABIC): string
    {
        if ($field === 'key') return self::number(false, $language);

        $parts = explode('.', $field);
        $its = end($parts);
        $name = $its === 'key' ? self::number(false, $language) : ($language === self::ARABIC ? Words::field($its) : self::english()['fields'][$its] ?? $its);

        return count($parts) === 1 ? $name : self::dataset($parts[0], $language) . ': ' . $name;
    }

    /** إحدى كلمات حقل، بمعناها في نوعها */
    public static function word(string $dataset, string $field, string $word, string $language = self::ARABIC): string
    {
        return $language === self::ARABIC ? Words::word($dataset, $field, $word) : self::english()['words'][$word] ?? $word;
    }

    public static function number(bool $isOfALine, string $language = self::ARABIC): string
    {
        return self::NUMBERS[$isOfALine ? 'line' : 'number'][$language];
    }

    /** @return array<string, array<string, string>> */
    private static function english(): array
    {
        return self::$english ??= require resource_path('data/file_labels.php');
    }
}
