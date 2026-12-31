<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * أبل تقول الحملةَ بقائمة أيّامها. فيصير كلُّ يومٍ صفّاً، والحملةُ بجانبه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/AppleAds.php
 */
final class AppleAds implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        // بلا أيّامها ليست جوابَ ما سُئل. تمضي كما هي ويرفضها القارئُ علناً.
        if (! is_array($told['granularMetrics'] ?? null)) {
            return [$told];
        }

        return array_map(
            static fn (mixed $day): array => (array) $day + ['@campaign' => $told['metadata']['id'] ?? null],
            array_values($told['granularMetrics']),
        );
    }
}
