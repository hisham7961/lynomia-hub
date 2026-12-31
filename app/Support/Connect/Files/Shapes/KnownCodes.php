<?php

namespace App\Support\Connect\Files\Shapes;

use ResourceBundle;

/**
 * رموزُ العملات والبلدان من بيانات اللغة المثبّتة، لا من قائمةٍ عندنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/KnownCodes.php
 */
final class KnownCodes
{
    /** @var array<string, true>|null */
    private static ?array $currencies = null;

    /** @var array<string, true>|null */
    private static ?array $countries = null;

    public static function exists(string $code): bool
    {
        self::$currencies ??= self::codes('ICUDATA-curr', 'Currencies', '/^[A-Z]{3}$/D');

        return self::isListed(self::$currencies, $code, 3);
    }

    public static function isACountry(string $code): bool
    {
        // حرفان يقفان عن مكان. و`ZZ` عن لا شيء، و`EU` وأمثالُها معروفةٌ وليست بلداناً
        self::$countries ??= array_diff_key(self::codes('ICUDATA-region', 'Countries', '/^[A-Z]{2}$/D'), ['ZZ' => true, 'EU' => true, 'EZ' => true, 'UN' => true, 'QO' => true, 'XA' => true, 'XB' => true]);

        return self::isListed(self::$countries, $code, 2);
    }

    /** @param  array<string, true>  $list */
    private static function isListed(array $list, string $code, int $letters): bool
    {
        // خادمٌ بلا بيانات لغة: يبقى الشكلُ وحدَه، كما يقبله الإدخال
        return $list === [] ? preg_match('/^[A-Z]{' . $letters . '}$/D', $code) === 1 : isset($list[$code]);
    }

    /** @return array<string, true> */
    private static function codes(string $bundle, string $of, string $like): array
    {
        $codes = [];
        $list = class_exists(ResourceBundle::class) ? ResourceBundle::create('en', $bundle)?->get($of) : null;
        if ($list instanceof ResourceBundle) foreach ($list as $code => $names) if (preg_match($like, (string) $code) === 1) $codes[(string) $code] = true;

        return $codes;
    }
}
