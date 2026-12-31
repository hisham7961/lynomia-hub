<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Adapters\Shapes\Amounts;
use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * أمازون تقول المبلغَ قائمةً بما صُنع منه، وحركةَ المال شجرةً منه. هنا توضع أجزاءُ الطلب تحت اسمٍ واحدٍ لكلّ، وتُفكّ
 * الحركةُ إلى ما بيع وما احتفظت به أمازون وما أعادته. ولا تُستعمل الأجزاءُ إلا حيث تبلغ ما تقوله أمازون عن الكلّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/AmazonSeller.php
 */
final readonly class AmazonSeller implements ShapesARow
{
    /** كلماتُ جزء، وتقوم أوّلُ ما يوجد فيه. وما لا يوافق شيئاً منها `other` واسمُه بجانبه. */
    private const PARTS = [
        'tax|\\bvat\\b' => 'tax', 'advertis|\bads?\b|sponsored' => 'advertising', 'reserve' => 'reserve', 'storage' => 'storage', 'commission|referral' => 'commission',
        'fba|fulfil' => 'fulfilment', 'shipping|postage|label' => 'shipping', '\\bcod\\b|cash on delivery' => 'cod',
        'reimburse|adjustment|correction' => 'adjustment', 'principal|principle|product charge|sales?\b' => 'charge', 'fee' => 'fee',
    ];

    /** حُجز مرّةً، ثم قيل ثانيةً حين أُطلق. */
    private const LET_GO = 'DEFERRED_RELEASED';

    public function shape(string $dataset, array $told): array
    {
        // حتى يصل الدفعُ إلى أمازون لا تقول مبلغاً ولا شيءَ على البائع. ويأتي الطلبُ حين يتغيّر.
        if ($dataset === 'orders' && ! isset($told['proceeds']['grandTotal']) && str_starts_with((string) ($told['fulfillment']['fulfillmentStatus'] ?? ''), 'PENDING')) {
            return [];
        }

        // أُطلق ويقف في القائمة نفسِها ثانيةً كحركةٍ مستقلّة.
        if ($dataset === 'returns' && ($told['transactionStatus'] ?? null) === self::LET_GO) {
            return [];
        }

        return [match ($dataset) {
            'orders' => $this->order($told),
            'returns' => $this->refund($told),
            'payouts' => $this->payout($told),
            // للبيع، أو يُعثر عليه فقط، أو لا هذا ولا ذاك: القائمةُ الفارغةُ تقول شيئاً هنا.
            'listings' => is_array($is = $told['summaries'][0]['status'] ?? null) ? ['@state' => in_array('BUYABLE', $is, true) ? 'BUYABLE' : 'NOT_BUYABLE'] + $told : $told,
            default => $told,
        }];
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private function order(array $told): array
    {
        $currency = $told['orderItems'][0]['product']['price']['unitPrice']['currencyCode'] ?? null;

        // طلبٌ أُلغي قد يفقد مبالغَه. ولا يُستحقّ عنه شيء.
        if (($told['fulfillment']['fulfillmentStatus'] ?? null) === 'CANCELLED' && ! isset($told['proceeds']['grandTotal']) && is_string($currency)) {
            $told['proceeds']['grandTotal'] = ['amount' => '0', 'currencyCode' => $currency];
        }

        $parts = $told['proceeds']['breakdowns'] ?? null;

        if (is_array($parts)) {
            $told['@charges'] = self::added($parts, ['GIFT_WRAP', 'COD_FEE', 'DELIVERY_TIP', 'OTHER']);
            $told['@off'] = self::positive(self::added($parts, ['DISCOUNT']));
        }

        foreach ((array) ($told['orderItems'] ?? []) as $nth => $item) {
            if (is_array($item['proceeds']['breakdowns'] ?? null)) {
                $told['orderItems'][$nth]['@off'] = self::positive(self::added($item['proceeds']['breakdowns'], ['DISCOUNT']));
            }
        }

        return $told;
    }

    /**
     * ما عاد إلى العميل هو ما يقف بجانب الرسوم؛ والحركةُ نفسُها أقلّ، لأنّ أمازون تعيد جزءاً من عندها.
     *
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private function refund(array $told): array
    {
        $sum = BigDecimal::zero();
        $leaves = self::parts($told);

        if ($leaves === null) {
            return $told;
        }

        foreach ($leaves as [$path, $amount]) {
            $sum = in_array(self::kind($path), ['charge', 'tax', 'shipping'], true) && preg_match('/expense|fee/i', $path) !== 1 ? $sum->plus($amount) : $sum;
        }

        return ['@given_back' => (string) $sum->negated()] + $told;
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private function payout(array $told): array
    {
        $isOpen = ($told['ProcessingStatus'] ?? null) === 'Open';
        $told['@state'] = $isOpen ? 'Open' : ($told['FundTransferStatus'] ?? null);

        if (! is_array($told['@movements'] ?? null)) {
            return $told;
        }

        $told['@items'] = [];

        foreach ($told['@movements'] as $movement) {
            // ما حُجز ليس في مال دفعة، وما أُطلق يأتي كحركةٍ أخرى.
            if (in_array($movement['transactionStatus'] ?? null, ['DEFERRED', self::LET_GO], true)) {
                continue;
            }

            $leaves = is_array($movement) ? self::parts($movement) : null;
            $whole = is_array($movement) ? $movement : [];
            $isRefund = ($whole['transactionType'] ?? null) === 'Refund';
            $type = (string) ($whole['transactionType'] ?? '');

            foreach ($leaves ?? [[$type, $whole['totalAmount']['currencyAmount'] ?? null]] as $nth => [$path, $amount]) {
                $kind = self::kind($path) === 'other' ? self::kind($type) : self::kind($path);
                $told['@items'][] = [
                    'key' => ($whole['transactionId'] ?? '').'|'.$nth, 'kind' => $isRefund && $kind === 'charge' ? 'refund' : $kind,
                    'amount' => $amount, 'order' => self::named($whole, 'ORDER_ID'),
                ] + $whole;
            }
        }

        // المفتوحةُ تتغيّر وهي تُسأل.
        $rest = $isOpen ? null : Unexplained::of($told['OriginalTotal']['CurrencyAmount'] ?? null, array_column($told['@items'], 'amount'));

        if ($rest !== null) {
            $told['@items'][] = ['key' => Unexplained::KEY, 'kind' => Unexplained::WORD, 'amount' => $rest, 'order' => null, 'totalAmount' => ['currencyCode' => $told['OriginalTotal']['CurrencyCode'] ?? null]];
        }

        return $told;
    }

    /** @param  array<string, mixed>  $movement */
    private static function named(array $movement, string $name): ?string
    {
        foreach ((array) ($movement['relatedIdentifiers'] ?? []) as $one) {
            if (($one['relatedIdentifierName'] ?? null) === $name) {
                return (string) ($one['relatedIdentifierValue'] ?? '') ?: null;
            }
        }

        return null;
    }

    /**
     * أطرافُ الشجرة بمبالغها، أو null حيث لا تبلغ الكلّ.
     *
     * @param  array<string, mixed>  $movement
     * @return list<array{0: string, 1: string}>|null
     */
    private static function parts(array $movement): ?array
    {
        $tree = $movement['breakdowns'] ?? null;
        $ends = self::ends(is_array($tree) ? (array) ($tree['breakdowns'] ?? $tree) : [], '');

        try {
            $sum = array_reduce($ends, static fn (BigDecimal $sum, array $one): BigDecimal => $sum->plus(Amounts::number($one[1])), BigDecimal::zero());

            return $ends !== [] && $sum->isEqualTo(Amounts::number($movement['totalAmount']['currencyAmount'] ?? null)) ? $ends : null;
        } catch (MathException) {
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $tree
     * @return list<array{0: string, 1: string}>
     */
    private static function ends(array $tree, string $above): array
    {
        $ends = [];

        foreach ($tree as $one) {
            $name = $above.' > '.($one['breakdownType'] ?? '');
            $below = (array) ($one['breakdowns'] ?? []);
            $ends = [...$ends, ...($below === [] ? [[$name, (string) ($one['breakdownAmount']['currencyAmount'] ?? '')]] : self::ends($below, $name))];
        }

        return $ends;
    }

    /** تُحسب آخرُ كلمةٍ في المسار تعني شيئاً: ضريبةٌ على رسمٍ ضريبة، ورسمٌ بين المبيعات رسم. */
    private static function kind(string $path): string
    {
        foreach (array_reverse(explode(' > ', $path)) as $step) {
            // «ProductAdsPayment» و«Product Charges» تُقرآن سواء.
            $step = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $step);

            foreach (self::PARTS as $words => $kind) {
                if (preg_match("/{$words}/i", $step) === 1) {
                    return $kind;
                }
            }
        }

        return 'other';
    }

    /**
     * @param  array<array-key, mixed>  $parts
     * @param  list<string>  $types
     */
    private static function added(array $parts, array $types): ?string
    {
        try {
            return (string) array_reduce($parts, static fn (BigDecimal $sum, mixed $one): BigDecimal => in_array($one['type'] ?? null, $types, true) ? $sum->plus(Amounts::number($one['subtotal']['amount'] ?? null)) : $sum, BigDecimal::zero());
        } catch (MathException) {
            return null;
        }
    }

    private static function positive(?string $amount): ?string
    {
        return $amount === null ? null : ltrim($amount, '-');
    }
}
