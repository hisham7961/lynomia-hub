<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\RoundingMode;

/**
 * هتزنر تقول سعرَ نوعٍ لكلِّ مكانٍ يُباع فيه، وهل يُستعمل قرصٌ أو عنوانٌ بتسمية من يستعمله.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Hetzner.php
 */
final class Hetzner implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $type = $told['server_type'] ?? $told['load_balancer_type'] ?? null;
        $place = $told['location']['name'] ?? null;

        foreach (is_array($type['prices'] ?? null) && is_string($place) ? $type['prices'] : [] as $price) {
            if (($price['location'] ?? null) === $place) {
                $told['@price'] = $price['price_monthly']['net'] ?? null;
            }
        }

        // يُقال بالجيجابايت، وبنصفها أيضاً.
        if (is_numeric($told['server_type']['memory'] ?? null)) {
            $told['@memory'] = (string) Amounts::number($told['server_type']['memory'])->multipliedBy(1_024)->toScale(0, RoundingMode::HalfUp);
        }

        // حيث لا يقف أيٌّ منهما في الجواب لا يُقال عنه شيء.
        foreach (['server', 'assignee_id'] as $user) {
            if (array_key_exists($user, $told)) {
                $told['@used'] = $told[$user] === null ? 'free' : 'used';
            }
        }

        return [$told];
    }
}
