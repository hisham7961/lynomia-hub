<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Adapters\Shapes\Amounts;
use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Arr;

/**
 * نون تعطي كلَّ قطعةٍ حالاً وسعراً ولا تعطي الطلبَ شيئاً. فالطلبُ حيث قطعُه، ويكلّف ما كلّفت التي لم تُخرج.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/NoonOrder.php
 */
final readonly class NoonOrder implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $pieces = is_array($told['items'] ?? null) ? array_filter($told['items'], is_array(...)) : [];
        $left = array_values(array_filter($pieces, static fn (array $one): bool => ($one['mp_status'] ?? null) !== 'MP_ITEM_STATUS_CANCELLED' && ($one['integration_status'] ?? null) !== 'INTEGRATION_ITEM_STATUS_OUT_OF_STOCK'));
        $all = static fn (string $of, string $is): bool => Arr::every($left, static fn (array $one): bool => ($one[$of] ?? null) === $is);
        $delivered = array_filter(array_column($left, 'delivered_at'));

        $told['@state'] = match (true) {
            $pieces === [] => null,
            $left === [] => 'cancelled',
            $all('delivery_status', 'DELIVERY_STATUS_DELIVERED') => 'delivered',
            $all('delivery_status', 'DELIVERY_STATUS_UNDELIVERED') => 'failed',
            $all('integration_status', 'INTEGRATION_ITEM_STATUS_SHIPPED') => 'shipped',
            Arr::some($left, static fn (array $one): bool => ($one['integration_status'] ?? null) === 'INTEGRATION_ITEM_STATUS_SHIPPED') => 'processing',
            default => 'confirmed',
        };
        $told['@delivered_at'] = $told['@state'] === 'delivered' && $delivered !== [] ? max($delivered) : null;

        try {
            $told['@total'] = $pieces === [] ? null : (string) array_reduce($left, static fn (BigDecimal $sum, array $one): BigDecimal => $sum->plus(Amounts::number($one['delivered_invoice_price'] ?? null)), BigDecimal::zero());
        } catch (MathException) {
            $told['@total'] = null;
        }

        return [$told];
    }
}
