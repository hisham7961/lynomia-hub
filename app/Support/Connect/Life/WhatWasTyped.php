<?php

namespace App\Support\Connect\Life;

use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Reading\FirstLook;

/**
 * ما كتبه شخصٌ لحساب، يُقاس بما يسمح البيانُ بكتابته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/WhatWasTyped.php
 */
final class WhatWasTyped
{
    /** مفتاحُ تطبيقٍ يوقّع أطولُ ما يُلصق */
    private const LONGEST_SECRET = 16_384;

    /**
     * بلا الخانات التي تُركت فارغةً ويجوز ذلك. واللازمةُ تبقى فتُقال.
     *
     * @param  array<array-key, mixed>  $settings
     * @return array<array-key, mixed>
     */
    public static function withoutTheEmpty(Manifest $manifest, array $settings): array
    {
        return array_filter($settings, static fn (mixed $value, int|string $key): bool => ! in_array($value, [null, ''], true) || ! ($manifest->settings[$key]['optional'] ?? false), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @return list<string> ما لا يصلح. والناقصُ تقوله {@see missing()}
     */
    public static function unfit(Manifest $manifest, array $settings): array
    {
        $problems = [];

        foreach ($settings as $key => $value) {
            if (! isset($manifest->settings[$key]) || ! self::fits($manifest->settings[$key], $value)) {
                $problems[] = 'setting_unfit:'.mb_substr((string) $key, 0, 40);
            }
        }

        return $problems;
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @return list<string>
     */
    public static function missing(Manifest $manifest, array $settings): array
    {
        return array_values(array_map(
            static fn (string $key): string => 'setting_missing:'.$key,
            array_keys(array_diff_key(array_filter($manifest->settings, static fn (array $one): bool => ! ($one['optional'] ?? false)), $settings)),
        ));
    }

    /** سطرٌ واحد، أو مفتاحٌ بين علامتيه. وغيرُهما لا يدخل رأسَ طلبٍ أو لا يخرج كما دخل */
    public static function isASecret(#[\SensitiveParameter] string $value): bool
    {
        return $value !== '' && strlen($value) <= self::LONGEST_SECRET && (preg_match('/^[\x20-\x7E]+$/D', $value) === 1
            || preg_match('/^-----BEGIN [A-Z ]+-----[\x20-\x7E\r\n]+-----END [A-Z ]+-----$/D', $value) === 1);
    }

    /** @param  array<string, mixed>  $told */
    private static function fits(array $told, mixed $value): bool
    {
        if (! is_string($value) || $value === '' || strlen($value) > 253) {
            return false;
        }

        return match (true) {
            isset($told['one_of']) => in_array($value, $told['one_of'], true),
            isset($told['pattern']) => preg_match($told['pattern'].'D', $value) === 1,
            default => match ($told['is'] ?? null) {
                'host' => $value === strtolower($value) && ManifestCheck::isAName($value),
                'zone' => FirstLook::isAZone($value),
                'currency' => preg_match('/^[A-Z]{3}$/D', $value) === 1,
                default => false,
            },
        };
    }
}
