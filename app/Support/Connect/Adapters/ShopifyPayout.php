<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * شوبيفاي تسمّي اتجاهَ الدفعة بجانب مبلغها. والمالُ الذي أخذته من البنك تحت الصفر هنا بأيِّ إشارةٍ قيل؛ وبلا اتجاهٍ لا
 * مبلغ، وتُنحّى الدفعة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/ShopifyPayout.php
 */
final readonly class ShopifyPayout implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $amount = $told['net']['amount'] ?? null;
        $told['net']['amount'] = match ($told['transactionType'] ?? null) {
            'DEPOSIT' => $amount,
            'WITHDRAWAL' => is_string($amount) ? '-'.ltrim($amount, '-') : null,
            default => null,
        };

        $items = $told['@items'] ?? null;
        $rest = is_array($items) ? Unexplained::of($told['net']['amount'], array_map(static fn (mixed $one): mixed => $one['net']['amount'] ?? null, $items)) : null;

        if ($rest !== null) {
            $of = ['amount' => $rest, 'currencyCode' => $told['net']['currencyCode'] ?? null];
            $told['@items'][] = ['id' => Unexplained::KEY, 'type' => Unexplained::WORD, 'amount' => $of, 'net' => $of];
        }

        return [$told];
    }
}
