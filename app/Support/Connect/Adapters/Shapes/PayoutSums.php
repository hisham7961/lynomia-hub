<?php

namespace App\Support\Connect\Adapters\Shapes;

use Illuminate\Support\Arr;

/**
 * ممَّ صُنعت دفعة، مجموعةً من بنودها حيث يقول المزوّدُ البنودَ ولا يقول المجاميع. كلُّ مجموعٍ كما يقوله الدافع، «احتُفظ
 * به» و«أُعيد» بلا إشارة، وما لا يوافق شيئاً `other` بإشارته. وبندٌ واحدٌ بلا مبلغه أو رسمه أو بعملةٍ أخرى فلا مجاميع.
 * ولا مجاميعَ لا تبلغ ما دُفع حيث كلُّه بين البنود.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/PayoutSums.php
 */
final class PayoutSums
{
    /** ما هو نفسُه رسمٌ أو احتياطيٌّ لا رسمَ عليه. ورسمٌ لم يُقل على غيره مجهول. */
    private const OF_NO_SALE = ['fee', 'commission', 'tax', 'reserve', 'release'];

    /**
     * @param  list<array<string, mixed>>  $items  لكلٍّ `kind` و`amount` و`fee` و`currency` و`on` ثوانيَ أو يوماً
     * @param  ?string  $paidOut  ما بلغته الدفعة، حيث لا يمكن أن ينقص البنودَ شيءٌ منه
     * @return array<string, mixed>
     */
    public static function of(array $items, ?string $paidOut = null): array
    {
        $currencies = array_column($items, 'currency');

        if ($items === [] || ! Arr::every($currencies, static fn (mixed $one): bool => is_string($one)) || count(array_unique($currencies)) !== 1) {
            return [];
        }

        $of = static fn (array $kinds): array => array_column(array_filter($items, static fn (array $one): bool => in_array($one['kind'], $kinds, true)), 'amount');
        $told = ['charge', 'cod', 'refund', 'reserve', 'release', 'fee', 'commission', 'tax'];
        $rest = array_column(array_filter($items, static fn (array $one): bool => ! in_array($one['kind'], $told, true)), 'amount');
        $days = array_filter(array_column($items, 'on'), static fn (mixed $one): bool => $one !== null);
        $sums = [
            '@gross' => Amounts::sum($of(['charge', 'cod'])),
            '@fees' => Amounts::less(Amounts::sum(array_map(static fn (array $one): mixed => $one['fee'] ?? (in_array($one['kind'], self::OF_NO_SALE, true) ? '0' : null), $items)), Amounts::sum($of(['fee', 'commission', 'tax']))),
            '@refunds' => Amounts::turned(Amounts::sum($of(['refund']))),
            '@held_back' => Amounts::turned(Amounts::sum($of(['reserve']))),
            '@released' => Amounts::sum($of(['release'])),
            '@other' => Amounts::sum($rest),
        ];

        $comesTo = Amounts::sum([$sums['@gross'], Amounts::turned($sums['@fees']), Amounts::turned($sums['@refunds']), Amounts::turned($sums['@held_back']), $sums['@released'], $sums['@other']]);
        $isWhole = $comesTo !== null && ($paidOut === null || Amounts::compare($comesTo, $paidOut) === 0);

        return ($isWhole ? $sums : []) + ($days === [] ? [] : ['@from' => min($days), '@to' => max($days)]);
    }
}
