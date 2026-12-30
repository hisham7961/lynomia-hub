<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * بايبال تكتب قائمةً واحدةً لكلِّ ما يقع في حساب: البيعُ والردُّ والاعتراضُ والسحبُ تختلف برمزها، والمالُ الخارجُ بسالب.
 * وأيُّ رمزٍ يُقرأ ماذا يقف في البيان؛ وهنا يُترك صفٌّ بالاتجاه الخطأ، لأنّ دفعةً دفعتها الشركةُ ليست بيعاً، وتُقال
 * المبالغُ كما يقولها النوع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/PayPal.php
 */
final class PayPal implements ShapesARow
{
    /** إلى أين يمضي مالُ كلٍّ، من جهة الحساب. */
    private const WAY = ['charges' => 1, 'refunds' => -1, 'disputes' => -1, 'payouts' => -1];

    public function shape(string $dataset, array $told): array
    {
        if ($dataset === 'balances') {
            return $this->balances($told);
        }

        $one = $told['transaction_info'] ?? null;
        $amount = $one['transaction_amount']['value'] ?? null;

        if (! is_array($one) || Amounts::sign($amount) === null) {
            return [$told];
        }

        if (Amounts::sign($amount) !== self::WAY[$dataset]) {
            return [];
        }

        $fee = $one['fee_amount']['value'] ?? null;
        $isTaken = in_array($one['transaction_status'] ?? null, ['S', 'V'], true);
        $made = ['@size' => self::WAY[$dataset] === 1 ? $amount : Amounts::turned($amount), '@fee' => $fee === null ? null : Amounts::turned($fee), '@fee_back' => Amounts::sign($fee) === 1 ? $fee : null];

        if (($one['paypal_reference_id_type'] ?? null) === 'TXN') {
            $made['@about'] = $one['paypal_reference_id'] ?? null;
        }

        if ($dataset === 'charges') {
            $made += ['@captured' => $isTaken ? $amount : '0', '@net' => $fee === null ? null : Amounts::sum([$amount, $fee]), '@taken_at' => $isTaken ? $one['transaction_initiation_date'] ?? null : null];
            // ما عُكس عاد كلُّه. وعن غيره تقول مرتجعاتُه.
            ($one['transaction_status'] ?? null) === 'V' && $made['@refunded'] = $amount;
        }

        return [$told + $made];
    }

    /**
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    private function balances(array $told): array
    {
        $rows = [];

        foreach ((array) ($told['balances'] ?? []) as $one) {
            foreach (['total_balance' => 'booked', 'available_balance' => 'available', 'withheld_balance' => 'reserved'] as $place => $kind) {
                if (isset($one[$place])) {
                    $rows[] = ['kind' => $kind, 'currency' => $one[$place]['currency_code'] ?? $one['currency'] ?? null, 'amount' => $one[$place]['value'] ?? null, 'at' => $told['as_of_time'] ?? null, '@read_on' => $told['@read_on'] ?? null];
                }
            }
        }

        return $rows;
    }
}
