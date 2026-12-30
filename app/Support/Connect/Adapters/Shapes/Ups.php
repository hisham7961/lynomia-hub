<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;
use Illuminate\Support\Arr;

/**
 * UPS تقول طرودَ شحنةٍ مع كلِّ ما وقع لكلٍّ، بساعة المكان وبساعة غرينتش. ومن رموزها لا يُقرأ إلا الاثنان المعلَنان:
 * وكلُّ ما عداهما مجهول.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Ups.php
 */
final class Ups implements ShapesARow
{
    private const MEANS = ['handed' => ['FS']];

    /** الرمزان المعلَنان: خرج للتسليم، وسُلّم. */
    private const KNOWN = ['OT', 'FS'];

    public function shape(string $dataset, array $told): array
    {
        // لجيرانه في الشحنة أرقامُهم ويُسأل عنهم وحدهم.
        if (isset($told['@number']) && ($told['trackingNumber'] ?? null) !== $told['@number']) {
            return [];
        }

        $places = [];

        foreach ((array) ($told['packageAddress'] ?? []) as $one) {
            is_array($one) && is_string($one['type'] ?? null) && $places[$one['type']] ??= (array) ($one['address'] ?? []);
        }

        [$from, $to] = [$places['ORIGIN'] ?? [], $places['DESTINATION'] ?? []];
        $events = [];

        foreach ((array) ($told['activity'] ?? []) as $one) {
            $place = (array) ($one['location']['address'] ?? []);
            $word = $one['status']['code'] ?? null;
            $isWhereItCameFrom = $word === 'FS' && isset($place['countryCode'], $from['countryCode'], $to['countryCode']) && $place['countryCode'] === $from['countryCode'] && $place['countryCode'] !== $to['countryCode'];
            $events[] = ['at' => self::moment($one), 'word' => $isWhereItCameFrom ? 'FS:where-it-came-from' : $word, 'country' => $place['countryCode'] ?? null, 'city' => $place['city'] ?? null];
        }

        // أين يقف الآن تقوله UPS وحدها أيضاً. وفي أيِّ قوائمها ذلك الرمزُ لم يُقل، فلا يُصدَّق إلا واحدٌ منهما.
        $now = $told['currentStatus']['code'] ?? null;
        $now = in_array($now, self::KNOWN, true) ? Arr::first(array_column($events, 'word'), static fn (mixed $word): bool => is_string($word) && str_starts_with($word, $now)) ?? $now : null;
        $its = Parcels::of($events, self::MEANS, $now);
        $days = $cash = [];

        foreach ((array) ($told['deliveryDate'] ?? []) as $one) {
            is_array($one) && preg_match('/^(\d{4})(\d{2})(\d{2})$/D', (string) ($one['date'] ?? ''), $met) === 1 && $days[$one['type'] ?? ''] ??= "{$met[1]}-{$met[2]}-{$met[3]}";
        }

        foreach ((array) ($told['paymentInformation'] ?? []) as $one) {
            // ICOD رسومٌ وضريبةٌ عند الحدود، وليست سعراً يدفعه العميلُ عن البضاعة.
            is_array($one) && ($one['type'] ?? null) === 'COD' && $cash[] = $one;
        }

        return [[...$told, ...$its, '@from' => $from, '@to' => $to, '@promised' => $days['RDD'] ?? $days['SDD'] ?? null, '@cash' => count($cash) === 1 ? $cash[0] : [],
            '@grams' => Parcels::grams($told['weight']['weight'] ?? null, $told['weight']['unitOfMeasurement'] ?? null),
            '@tries' => null, '@first_try' => null]];
    }

    private static function moment(mixed $one): ?string
    {
        if (! is_array($one)) {
            return null;
        }

        $isWorld = isset($one['gmtDate'], $one['gmtTime']);
        $day = (string) ($isWorld ? $one['gmtDate'] : $one['date'] ?? '');
        // صفرٌ قبل الساعة يُترك.
        $time = str_pad((string) preg_replace('/\D/', '', (string) ($isWorld ? $one['gmtTime'] : $one['time'] ?? '')), 6, '0', STR_PAD_LEFT);

        if (preg_match('/^\d{8}$/D', $day) !== 1 || preg_match('/^([01]\d|2[0-3])([0-5]\d)([0-5]\d)$/D', $time) !== 1 || (! $isWorld && ! isset($one['time']))) {
            return null;
        }

        $offset = $isWorld ? 'Z' : (is_string($one['gmtOffset'] ?? null) ? $one['gmtOffset'] : '');

        return Parcels::moment(implode('-', [substr($day, 0, 4), substr($day, 4, 2), substr($day, 6, 2)]).'T'.implode(':', str_split($time, 2)).$offset, $one['location']['address']['countryCode'] ?? null);
    }
}
