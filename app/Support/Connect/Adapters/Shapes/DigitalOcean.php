<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\Exception\MathException;

/**
 * DigitalOcean تقول عن منتجٍ في يومٍ كم كلّف وبجانبه ما خُصم. وهنا كلٌّ وحده.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/DigitalOcean.php
 */
final class DigitalOcean implements ShapesARow
{
    private const PARTS = ['gross' => 'usage', 'discount' => 'discount', 'credit' => 'credit'];

    public function shape(string $dataset, array $told): array
    {
        if ($dataset === 'resources') {
            return [(isset($told['droplet_ids']) ? ['@used' => $told['droplet_ids'] === [] ? 'free' : 'used'] : []) + $told];
        }

        $rows = [];

        foreach (self::PARTS as $part => $kind) {
            // ما خُصم يُقال صفراً حيث لم يُخصم. وما كلّف يقف دائماً.
            if ($part === 'gross' || self::isSomething($told[$part] ?? null)) {
                $rows[] = ['@part' => $kind, '@amount' => $told[$part] ?? null, '@category' => $part === 'gross' ? ByName::of((string) ($told['name'] ?? '')) : 'credit'] + $told;
            }
        }

        return $rows;
    }

    private static function isSomething(mixed $amount): bool
    {
        try {
            return $amount !== null && ! Amounts::number($amount)->isZero();
        } catch (MathException) {
            // لا مبلغَ أصلاً: يمضي فيُنحّى علناً.
            return true;
        }
    }
}
