<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Adapters\Shapes\Amounts;
use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * ترينديول تقول السطرَ بسعر القطعة، والمرتجعَ بقطعه، والحركةَ بما بيع وعمولتُه بجانبه. وهنا يأخذ السطرُ والمرتجعُ
 * مجموعيهما، وتصير الحركةُ ما حرّكته وما احتفظت به ترينديول.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/TrendyolSeller.php
 */
final readonly class TrendyolSeller implements ShapesARow
{
    /** ما سُئل عنه بسؤالٍ لكلّ، لأنّ أسماءَ الأنواع في الجواب كلماتٌ تركيّة. */
    private const MOVED = ['sold' => 'charge', 'back' => 'refund', 'off' => 'adjustment', 'commission' => 'commission', 'delivery' => 'shipping', 'withheld' => 'tax', 'billed' => 'fee', 'rest' => 'other'];

    public function shape(string $dataset, array $told): array
    {
        try {
            return match ($dataset) {
                'orders' => [self::order($told)],
                'returns' => [self::back($told)],
                'listings' => self::listed($told),
                'payouts' => [self::paid($told)],
                default => [$told],
            };
        } catch (MathException) {
            // مبلغٌ ليس مبلغاً: بلا مجاميعه يُنحّى الصفُّ ويُرى هناك.
            return [$told];
        }
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private static function order(array $told): array
    {
        $told['@pay'] = ($told['isCod'] ?? null) === true ? 'cod' : ($told['paymentMethod'] ?? null);

        foreach (self::things($told['lines'] ?? null) as $at => $line) {
            $pieces = Amounts::number($line['quantity'] ?? null);
            $told['lines'][$at]['@total'] = (string) $pieces->multipliedBy(Amounts::number($line['lineUnitPrice'] ?? null));
            $told['lines'][$at]['@off'] = (string) $pieces->multipliedBy(Amounts::number($line['lineTotalDiscount'] ?? 0));
        }

        return $told;
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private static function back(array $told): array
    {
        $all = [];
        $sum = BigDecimal::zero();

        foreach (self::things($told['items'] ?? null) as $at => $item) {
            $stages = array_map(static fn (array $one): string => (string) ($one['claimItemStatus']['name'] ?? ''), self::things($item['claimItems'] ?? null));
            $kept = count(array_filter($stages, static fn (string $one): bool => ! in_array($one, ['Rejected', 'Cancelled'], true)));
            $amount = Amounts::number($item['orderLine']['price'] ?? null)->multipliedBy($kept);
            $told['items'][$at]['@pieces'] = $kept;
            $told['items'][$at]['@amount'] = (string) $amount;
            $sum = $sum->plus($amount);
            $all = [...$all, ...$stages];
        }

        $told['@amount'] = (string) $sum;
        $told['@stage'] = match (true) {
            in_array('Accepted', $all, true) => 'approved',
            array_intersect(['WaitingInAction', 'WaitingFraudCheck', 'Unresolved', 'InAnalysis'], $all) !== [] => 'received',
            in_array('Created', $all, true) => 'asked',
            array_diff($all, ['Rejected', 'Cancelled']) === [] && $all !== [] => 'refused',
            default => 'unknown',
        };

        return $told;
    }

    /**
     * ما على الرفّ يأتي من سؤالٍ له ويوضع بجانب القطعة ذات الرقم نفسِه.
     *
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    private static function listed(array $told): array
    {
        $stock = array_column(array_merge(...array_map(static fn (array $one): array => self::things($one['variants'] ?? null), self::things($told['@stock'] ?? null))), 'quantity', 'variantId');

        return array_values(array_map(static fn (array $one): array => ['of' => $told, '@stock' => $stock[$one['variantId'] ?? ''] ?? null, '@state' => match (true) {
            ($one['archived'] ?? false) === true => 'ended',
            ($one['locked'] ?? false) === true, ($one['blacklisted'] ?? false) === true => 'hidden',
            default => ($one['onSale'] ?? null) === true ? 'live' : 'hidden',
        }] + $one, self::things($told['variants'] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, mixed>
     */
    private static function paid(array $told): array
    {
        $told['@items'] = [];

        foreach (self::MOVED as $from => $kind) {
            foreach (self::things($told['@'.$from] ?? null) as $one) {
                $moved = Amounts::number($one['credit'] ?? 0)->minus(Amounts::number($one['debt'] ?? 0));
                $told['@items'][] = ['@kind' => $kind, '@amount' => (string) $moved, '@key' => ($one['id'] ?? '').''] + $one;
                $kept = Amounts::number($one['commissionAmount'] ?? 0)->abs();

                // حيث صُحّحت العمولةُ نفسُها فالحركةُ هي العمولة وتقف هناك.
                if (in_array($from, ['sold', 'back', 'off'], true) && ! $kept->isZero()) {
                    $told['@items'][] = ['@kind' => 'commission', '@amount' => (string) ($moved->isNegative() ? $kept : $kept->negated()), '@key' => ($one['id'] ?? '').'-commission'] + $one;
                }
            }
        }

        $rest = Unexplained::of($told['amount'] ?? null, array_column($told['@items'], '@amount'));

        if ($rest !== null) {
            $told['@items'][] = ['@kind' => Unexplained::WORD, '@amount' => $rest, '@key' => Unexplained::KEY];
        }

        return $told;
    }

    /** @return array<int, array<string, mixed>> */
    private static function things(mixed $told): array
    {
        return is_array($told) ? array_filter($told, is_array(...)) : [];
    }
}
