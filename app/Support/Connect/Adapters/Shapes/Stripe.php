<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;
use Illuminate\Support\Arr;

/**
 * ما تقوله سترايب عن شيءٍ واحدٍ في مواضعَ عدّة. الدفعةُ تقول في ثلاثة حقولٍ إلى أين وصلت، ورسمُها في حركة الرصيد
 * وبعملته، وعملاتٌ قليلةٌ تُعدّ بخلاف ISO 4217 (docs.stripe.com/currencies).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Stripe.php
 */
final class Stripe implements ShapesARow
{
    /** تُعدّ بمنزلتين وليس لها منازل، والأرياري بلا منازل وله بعضُها. */
    private const PLACES = ['isk' => 2, 'ugx' => 2, 'mga' => 0];

    private const HOLDS = ['reserve_hold', 'reserve_release', 'reserved_funds', 'reserve_transaction', 'payment_network_reserve_hold', 'payment_network_reserve_release', 'payout_minimum_balance_hold', 'payout_minimum_balance_release'];

    private const KINDS = [
        'charge' => 'charge', 'payment' => 'charge',
        'refund' => 'refund', 'payment_refund' => 'refund', 'refund_failure' => 'refund', 'payment_failure_refund' => 'refund', 'payment_reversal' => 'refund',
        'stripe_fee' => 'fee', 'stripe_fx_fee' => 'fee', 'tax_fee' => 'tax', 'adjustment' => 'adjustment',
    ];

    public function shape(string $dataset, array $told): array
    {
        return match ($dataset) {
            'charges' => [$this->charge($told)],
            'refunds' => $this->refund($told),
            'disputes' => [$this->dispute($told)],
            'payouts' => [$this->payout($told)],
            'balances' => $this->balances($told),
            default => [$told],
        };
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private function charge(array $told): array
    {
        $currency = $told['currency'] ?? null;
        $isCaptured = ($told['captured'] ?? null) === true && ($told['status'] ?? null) === 'succeeded';
        $isPart = $isCaptured && Amounts::compare($told['amount_captured'] ?? null, $told['amount'] ?? null) === -1;
        $given = $told['amount_refunded'] ?? null;

        $told['@state'] = match (true) {
            ($told['status'] ?? null) === 'failed' => 'failed',
            // في الطريق، كخصمٍ من بنكٍ يأخذ أيّاماً. وهذا ليس مالاً ولا تفويضاً.
            ($told['status'] ?? null) !== 'succeeded' => 'unknown',
            $isPart => 'partly_captured',
            $isCaptured => 'captured',
            // ما حُجز فقط يعود كلُّه حين يُلغى أو تنتهي مدّتُه.
            ($told['refunded'] ?? null) === true => 'voided',
            default => 'authorised',
        };
        $told['@amount'] = $this->of($told['amount'] ?? null, $currency);
        $told['@captured'] = $isCaptured ? $this->of($told['amount_captured'] ?? null, $currency) : '0';

        // بعد أن يُؤخذ جزءٌ قد يُقال الباقي «أُعيد» وهو لم يأتِ. ولا تعرف إلا المرتجعات.
        if (! $isPart || Amounts::sign($given) === 0) {
            $told['@refunded'] = $isCaptured ? $this->of($given, $currency) : '0';
        }

        $way = $told['payment_method_details']['type'] ?? null;
        $told['@way'] = isset($told['payment_method_details']['card']['wallet']['type']) ? 'card_in_a_wallet' : $way;
        $told['@scheme'] = $told['payment_method_details']['card']['brand'] ?? null;

        return [...$told, ...$this->settled($told['balance_transaction'] ?? null, $currency, $isCaptured)];
    }

    /**
     * ما صار إليه في الرصيد. ورسمٌ بعملةٍ غيرِ عملة الدفعة ليس من مبالغها: يُترك هنا ويقف مع بنود التحويل بعملته.
     *
     * @return array<string, mixed>
     */
    private function settled(mixed $moved, mixed $currency, bool $isCaptured): array
    {
        if (! is_array($moved) || ! isset($moved['currency'])) {
            return $isCaptured ? [] : ['@fee' => null];
        }

        $own = $moved['currency'];
        $at = $isCaptured ? ['@captured_at' => $moved['created'] ?? null] : [];

        if ($own !== $currency) {
            return $at + ['@paid_currency' => $own, '@paid_amount' => $this->of($moved['amount'] ?? null, $own), '@rate' => $moved['exchange_rate'] ?? null];
        }

        $taxes = array_column(array_filter((array) ($moved['fee_details'] ?? []), static fn (mixed $one): bool => ($one['type'] ?? null) === 'tax'), 'amount');
        $tax = Amounts::sum($taxes);

        return $at + ['@fee' => $this->of(Amounts::less($moved['fee'] ?? null, $tax), $own), '@fee_tax' => $this->of($tax, $own), '@net' => $this->of($moved['net'] ?? null, $own)];
    }

    /**
     * ردُّ ما كان محجوزاً فقط لا يعيد مالاً، لأنّ شيئاً لم يأتِ.
     *
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    private function refund(array $told): array
    {
        $charge = $told['charge'] ?? null;

        if (is_array($charge) && ($charge['captured'] ?? null) === false) {
            return [];
        }

        return [['@amount' => $this->of($told['amount'] ?? null, $told['currency'] ?? null), '@charge' => is_array($charge) ? $charge['id'] ?? null : $charge] + $told];
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private function dispute(array $told): array
    {
        $currency = $told['currency'] ?? null;
        $told['@amount'] = $this->of($told['amount'] ?? null, $currency);
        $moved = $told['balance_transactions'] ?? null;

        if (is_array($moved) && $moved !== [] && Arr::every($moved, static fn (mixed $one): bool => is_array($one) && ($one['currency'] ?? null) === $currency)) {
            $told['@fee'] = $this->of(Amounts::sum(array_column($moved, 'fee')), $currency);
            $told['@recovered'] = $this->of(Amounts::sum(array_column(array_filter($moved, static fn (array $one): bool => Amounts::sign($one['amount'] ?? null) === 1), 'amount')), $currency);
        }

        return $told;
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private function payout(array $told): array
    {
        $currency = $told['currency'] ?? null;
        $told['@amount'] = $this->of($told['amount'] ?? null, $currency);
        $told['@arrived'] = ($told['status'] ?? null) === 'paid' ? $told['arrival_date'] ?? null : null;
        $told['@reference'] = $told['trace_id']['value'] ?? $told['statement_descriptor'] ?? null;

        if (! isset($told['@items'])) {
            return $told;
        }

        // التحويلُ يقف بين بنوده هو، كما خرج من الرصيد.
        $items = array_values(array_filter((array) $told['@items'], static fn (mixed $one): bool => is_array($one) && ($one['type'] ?? null) !== 'payout'));

        // تحويلُ مالٍ بلا شيءٍ فيه تحويلٌ لم يُقل عنه بعد.
        if ($items === [] && Amounts::sign($told['amount'] ?? null) !== 0) {
            unset($told['@items']);

            return $told;
        }

        $told['@items'] = array_map(fn (array $one): array => $this->item($one), $items);

        return [...$told, ...($told['@amount'] === null ? [] : PayoutSums::of($told['@items'], $told['@amount']))];
    }

    /**
     * @param  array<string, mixed>  $one
     * @return array<string, mixed>
     */
    private function item(array $one): array
    {
        $source = is_string($one['source'] ?? null) ? $one['source'] : null;
        $type = is_string($one['type'] ?? null) ? $one['type'] : '';
        $kind = match (true) {
            in_array($type, self::HOLDS, true) => Amounts::sign($one['amount'] ?? null) === 1 ? 'release' : 'reserve',
            // الاعتراضُ يُقال تسويةً مصدرُها الاعتراض.
            $type === 'adjustment' && preg_match('/^d[pu]_/', (string) $source) === 1 => 'dispute',
            default => self::KINDS[$type] ?? 'other',
        };
        $currency = is_string($one['currency'] ?? null) ? $one['currency'] : null;

        return [
            'id' => $one['id'] ?? null, 'kind' => $kind, 'for_key' => $source, 'for_kind' => $source === null ? null : (in_array($kind, ['charge', 'refund', 'dispute'], true) ? $kind : 'other'),
            'amount' => $this->of($one['amount'] ?? null, $currency), 'fee' => $this->of($one['fee'] ?? null, $currency), 'net' => $this->of($one['net'] ?? null, $currency),
            'currency' => $currency, 'on' => $one['created'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    private function balances(array $told): array
    {
        $rows = [];

        foreach (['available' => 'available', 'pending' => 'pending', 'connect_reserved' => 'reserved'] as $list => $kind) {
            foreach ((array) ($told[$list] ?? []) as $one) {
                $rows[] = ['kind' => $kind, 'currency' => $one['currency'] ?? null, 'amount' => $this->of($one['amount'] ?? null, $one['currency'] ?? null), '@read_at' => $told['@read_at'] ?? null, '@read_on' => $told['@read_on'] ?? null];
            }
        }

        return $rows;
    }

    private function of(mixed $given, mixed $currency): ?string
    {
        return Amounts::ofSmallest($given, $currency, self::PLACES[is_string($currency) ? $currency : ''] ?? null);
    }
}
