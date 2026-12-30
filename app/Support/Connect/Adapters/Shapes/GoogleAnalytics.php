<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * تحليلاتُ جوجل تقول «(not set)» حيث لا يُعرف البلد، وهو ليس بلداً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/GoogleAnalytics.php
 */
final class GoogleAnalytics implements ShapesARow
{
    /** أين يقف البلدُ بين ما يسأل عنه البيان. */
    private const COUNTRY = 5;

    public function shape(string $dataset, array $told): array
    {
        $country = $told['dimensionValues'][self::COUNTRY]['value'] ?? null;

        return [$told + ['@country' => is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) === 1 && $country !== 'ZZ' ? $country : null]];
    }
}
