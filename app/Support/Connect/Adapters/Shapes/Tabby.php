<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * تابي تقول دفعةً مع ما أُخذ منها وما أُعيد. و«مفوَّض» ليس مالاً بعد، و`CLOSED` تقول إنّ الكلَّ أُخذ وتقول إنّها أُغلقت
 * بلا شيء: لا يميّزهما إلا ما أُخذ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Tabby.php
 */
final class Tabby implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $captures = $told['captures'] ?? null;
        $refunds = $told['refunds'] ?? null;

        // تابي لا تكتب قائمةً حيث لا شيء.
        if (! isset($told['id'], $told['amount'], $told['status']) || ! is_array($captures ??= []) || ! is_array($refunds ??= [])) {
            return [$told];
        }

        if ($dataset === 'refunds') {
            return array_values(array_map(static fn (mixed $one): array => (is_array($one) ? $one : []) + ['@payment' => $told], $refunds));
        }

        $amount = static fn (mixed $one): mixed => $one['amount'] ?? null;
        $captured = $captures === [] ? '0' : Amounts::sum(array_map($amount, $captures));
        $isAll = $captured !== null && Amounts::compare($captured, $told['amount']) >= 0;

        return [[...$told,
            '@captured' => $captured,
            '@refunded' => $refunds === [] ? '0' : Amounts::sum(array_map($amount, $refunds)),
            '@captured_at' => $captures === [] ? null : max(array_column($captures, 'created_at') ?: [null]),
            '@state' => match (true) {
                $told['status'] === 'AUTHORIZED' && $captures === [] => 'authorised',
                $told['status'] === 'CLOSED' && $captures === [] => 'voided',
                in_array($told['status'], ['AUTHORIZED', 'CLOSED'], true) => $isAll ? 'captured' : 'partly_captured',
                default => $told['status'],
            },
        ]];
    }
}
