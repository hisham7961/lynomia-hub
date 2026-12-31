<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Adapters\Shapes\Amounts;
use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * لـWooCommerce حالٌ واحدةٌ للطلب ولا حالَ لدفعه: «processing» تقوم لطلبٍ دُفع ببطاقةٍ ولطلبٍ سيُدفع عند الباب. وهل دُفع
 * يقوله يومُ دفعه ومرتجعاتُه، ويأتي تحت `@paid`. وسلّةٌ مفتوحةٌ عند الدفع مسودّةٌ في القائمة نفسِها وليست طلباً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/WooCommerceOrder.php
 */
final readonly class WooCommerceOrder implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $state = $told['status'] ?? null;

        if (in_array($state, ['checkout-draft', 'auto-draft'], true)) {
            return [];
        }

        foreach (is_array($told['line_items'] ?? null) ? $told['line_items'] : [] as $nth => $line) {
            $told['line_items'][$nth] = is_array($line) ? ['@piece' => self::piece($line)] + $line : $line;
        }

        // بلا يوم الدفع في الجواب لا يعرف أحد.
        return [! array_key_exists('date_paid_gmt', $told) ? $told : ['@paid' => match (true) {
            $state === 'refunded' => 'refunded',
            $state === 'failed' => 'failed',
            ($told['refunds'] ?? []) !== [] => 'partly_refunded',
            default => ($told['date_paid_gmt'] ?? '') !== '' ? 'paid' : 'unpaid',
        }] + $told];
    }

    /**
     * كم كلّفت القطعةُ قبل الخصم الذي يقف بجانبها. و`price` المتجر مخصومٌ أصلاً.
     *
     * @param  array<string, mixed>  $line
     */
    private static function piece(array $line): ?string
    {
        try {
            return (string) Amounts::number($line['subtotal'] ?? null)->dividedBy(Amounts::number($line['quantity'] ?? null), 6, RoundingMode::HalfUp)->strippedOfTrailingZeros();
        } catch (MathException) {
            return null;
        }
    }
}
