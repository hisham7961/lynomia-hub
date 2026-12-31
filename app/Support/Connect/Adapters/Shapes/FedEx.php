<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\LaidAside;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\ShapesARow;

/**
 * فيديكس تقول رقماً مع كلِّ ما أُرسل تحته يوماً. وحيث أُعطي مرّتين لا يستطيع إلا المرسلُ أن يقول أيُّهما له، فلا يؤخذ
 * أيٌّ منهما؛ وعيبُ رقمٍ يقف في جوابٍ سليمٍ خطأً بجانبه. واثنان منها فقط يقولان إنّ فيديكس لا تعرف الرقم.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/FedEx.php
 */
final class FedEx implements ShapesARow
{
    private const MEANS = ['fetched' => ['PU', 'DO', 'IP', 'PX'], 'tried' => ['DE'], 'handed' => ['DL'], 'turned' => ['RS'], 'over' => ['CA']];

    private const NOT_THERE = ['TRACKING.TRACKINGNUMBER.NOTFOUND', 'TRACKING.DATA.NOTFOUND'];

    public function shape(string $dataset, array $told): array
    {
        $results = $told['trackResults'] ?? null;

        if (! is_array($results)) {
            return [$told];
        }

        $number = is_string($told['trackingNumber'] ?? null) ? $told['trackingNumber'] : null;
        $one = $results[0] ?? null;

        if (isset($one['error'])) {
            $code = $one['error']['code'] ?? null;

            return in_array($code, self::NOT_THERE, true) ? [] : throw new LaidAside(match (true) {
                $code === 'TRACKING.DATA.NOTUNIQUE' => 'number_twice', is_string($code) && str_starts_with($code, 'TRACKING.') => 'not_answered', default => Refused::THEIR_FAULT,
            }, $number);
        }

        if (count($results) > 1) {
            throw new LaidAside('number_twice', $number);
        }

        if (! is_array($one)) {
            return $results === [] ? [] : throw new LaidAside('not_a_row', $number);
        }

        $times = [];

        foreach ((array) ($one['dateAndTimes'] ?? []) as $time) {
            is_array($time) && is_string($time['type'] ?? null) && $times[$time['type']] ??= $time['dateTime'] ?? null;
        }

        $events = array_map(static fn (mixed $event): array => [
            'at' => Parcels::moment($event['date'] ?? null, $event['scanLocation']['countryCode'] ?? null), 'word' => $event['eventType'] ?? null,
            'country' => $event['scanLocation']['countryCode'] ?? null, 'city' => $event['scanLocation']['city'] ?? null,
        ], array_values(array_filter((array) ($one['scanEvents'] ?? []), is_array(...))));
        $status = (array) ($one['latestStatusDetail'] ?? []);
        $from = $one['originLocation']['locationContactAndAddress']['address'] ?? $one['shipperInformation']['address'] ?? [];
        $to = $one['recipientInformation']['address'] ?? $one['lastUpdatedDestinationAddress'] ?? [];
        $its = Parcels::of($events, self::MEANS, is_string($status['code'] ?? null) ? $status['code'] : null);
        $grams = null;

        foreach ((array) ($one['packageDetails']['weightAndDimensions']['weight'] ?? []) as $weight) {
            $grams ??= is_array($weight) ? Parcels::grams($weight['value'] ?? null, $weight['unit'] ?? null) : null;
        }

        // عدُّها غيرُ موصوف. وطردٌ سُلّم من أوّل مرّةٍ يُقال بلا محاولة، فمحاولةٌ واحدةٌ بجانب تسليمٍ واحدٍ لا تقول أكانت قبله
        // واحدة.
        $attempts = $one['deliveryDetails']['deliveryAttempts'] ?? null;
        $attempts = is_scalar($attempts) && preg_match('/^\d{1,3}$/D', (string) $attempts) === 1 ? (int) $attempts : 0;
        $tries = $attempts === 1 && $its['@tries'] === 1 && $its['@delivered'] !== null ? null : max($attempts, (int) $its['@tries']);

        return [[...$told, ...$its,
            '@service' => $one['serviceDetail']['type'] ?? null, '@picked' => $its['@picked'] ?? Parcels::moment($times['ACTUAL_PICKUP'] ?? null),
            '@promised' => is_string($by = $times['COMMITMENT'] ?? $times['ESTIMATED_DELIVERY'] ?? null) ? substr($by, 0, 10) : null,
            '@tries' => $tries === 0 ? null : $tries,
            '@failure' => $status['ancillaryDetails'][0]['reasonDescription'] ?? null, '@grams' => $grams, '@from' => $from, '@to' => $to,
        ]];
    }
}
