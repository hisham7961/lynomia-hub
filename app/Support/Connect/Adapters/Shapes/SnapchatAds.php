<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * ما تقوله سناب شات عن حملةٍ أو مجموعةٍ أو إعلانٍ أو تصميم. كلٌّ يأتي ملفوفاً باسمه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/SnapchatAds.php
 */
final class SnapchatAds implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        if ($dataset === 'creatives') {
            return [$told + ['@path' => Landing::path($told['creative']['web_view_properties']['url'] ?? null)]];
        }

        $one = (array) ($told['campaign'] ?? $told['adsquad'] ?? $told['ad'] ?? []);

        // «مفعَّل» لا تقول بعدُ أيعمل: ذلك في قائمة أسباب، أوّلُها أوّلاً.
        return [$told + ['@said' => ($one['status'] ?? null) === 'ACTIVE' ? $one['delivery_status'][0] ?? 'ACTIVE' : $one['status'] ?? null]];
    }
}
