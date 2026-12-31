<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Adapters\Shapes\Amounts;
use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * ماجنتو تكتب منتجاً بمقاسات، ومجموعةً، سطراً للكلّ وسطراً لكلِّ جزء، وفي كليهما مبالغ. لا يبقى إلا سطرُ الكلّ وإلا عُدّ
 * البيعُ مرّتين. وما دُفع يُعرف من المجاميع: حالُ الطلب تقول إلى أين وصل لا أنّ مالَه وصل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/MagentoOrder.php
 */
final readonly class MagentoOrder implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $lines = is_array($told['items'] ?? null) ? array_filter($told['items'], is_array(...)) : null;

        if ($lines !== null) {
            $told['items'] = array_values(array_filter($lines, static fn (array $one): bool => $dataset === 'returns' ? isset($one['row_total']) : ($one['parent_item_id'] ?? null) === null));
        }

        if ($dataset === 'orders') {
            $told['@paid'] = self::paid($told);
        }

        return [$told];
    }

    /** @param  array<string, mixed>  $told */
    private static function paid(array $told): string
    {
        try {
            [$whole, $paid, $back] = array_map(static fn (string $of): BigDecimal => Amounts::number($told[$of] ?? 0), ['grand_total', 'total_paid', 'total_refunded']);
        } catch (MathException) {
            return 'unknown';
        }

        return match (true) {
            $back->isPositive() => $back->isLessThan($paid) ? 'partly_refunded' : 'refunded',
            $paid->isZero() => $whole->isZero() ? 'paid' : 'unpaid',
            default => $paid->isLessThan($whole) ? 'partly_paid' : 'paid',
        };
    }
}
