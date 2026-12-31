<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * لـDHL خمسُ كلماتٍ لكلِّ فروعها. و«سُلّم» تقف أيضاً على طردٍ عاد، ولا كلمةَ لطريق العودة: ما سُلّم حيث خرج لا حيث كان
 * ذاهباً لا يُقال عنه «سُلّم».
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Dhl.php
 */
final class Dhl implements ShapesARow
{
    private const MEANS = ['fetched' => ['transit'], 'handed' => ['delivered']];

    public function shape(string $dataset, array $told): array
    {
        $country = static fn (mixed $place): mixed => is_array($place) ? $place['address']['countryCode'] ?? null : null;
        $city = static fn (mixed $place): mixed => is_array($place) ? $place['address']['addressLocality'] ?? null : null;
        [$from, $to] = [$country($told['origin'] ?? null), $country($told['destination'] ?? null)];
        $word = static function (mixed $one) use ($country, $from, $to): ?string {
            $at = is_array($one) ? $country($one['location'] ?? null) : null;
            $its = is_array($one) && is_string($one['statusCode'] ?? null) ? $one['statusCode'] : null;

            return $its === 'delivered' && $at !== null && $at === $from && $to !== null && $at !== $to ? 'delivered:where-it-came-from' : $its;
        };
        $events = array_map(static fn (mixed $one): array => ['at' => Parcels::moment($one['timestamp'] ?? null, $country($one['location'] ?? null)), 'word' => $word($one), 'country' => $country($one['location'] ?? null), 'city' => $city($one['location'] ?? null)],
            array_values(array_filter((array) ($told['events'] ?? []), is_array(...))));
        $promised = $told['estimatedDeliveryTimeFrame']['estimatedThrough'] ?? $told['estimatedTimeOfDelivery'] ?? null;
        $weight = $told['details']['weight'] ?? null;

        return [[...$told, ...Parcels::of($events, self::MEANS, $word($told['status'] ?? null)), '@promised' => is_string($promised) ? substr($promised, 0, 10) : null, '@grams' => is_array($weight) ? Parcels::grams($weight['value'] ?? null, $weight['unitText'] ?? null) : null]];
    }
}
