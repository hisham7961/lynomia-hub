<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * حملةٌ في أمازون. ما يعمل في أسواقٍ عدّةٍ له في كلٍّ رقمٌ وحالٌ وميزانيّة، وأيّامُه تُقال بها: فهو عدّةُ حملات.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/AmazonAds.php
 */
final class AmazonAds implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $markets = array_values(array_filter((array) ($told['marketplaceConfigurations'] ?? []), is_array(...)));

        if ($markets === []) {
            $alone = count((array) ($told['marketplaces'] ?? [])) === 1 ? ((array) $told['marketplaces'])[0] : null;

            return [self::one($told, $told['campaignId'] ?? null, is_string($alone) ? $alone : null, [])];
        }

        return array_map(static fn (array $market): array => self::one($told, $market['campaignId'] ?? null, is_string($market['marketplace'] ?? null) ? $market['marketplace'] : null, (array) ($market['overrides'] ?? [])), $markets);
    }

    /**
     * @param  array<string, mixed>  $told
     * @param  array<string, mixed>  $own  ما يختلف في هذا السوق
     * @return array<string, mixed>
     */
    private static function one(array $told, mixed $key, ?string $market, array $own): array
    {
        $budgets = [];

        foreach ((array) ($told['budgets'] ?? []) as $budget) {
            $value = (array) ($budget['budgetValue']['monetaryBudgetValue'] ?? []);
            $here = array_values(array_filter((array) ($value['marketplaceSettings'] ?? []), static fn (mixed $one): bool => is_array($one) && ($one['marketplace'] ?? null) === $market));
            $budgets[(string) ($budget['recurrenceTimePeriod'] ?? '')] ??= $here[0]['monetaryBudget'] ?? $value['monetaryBudget'] ?? null;
        }

        return [
            '@key' => $key, '@markets' => $market === null ? [] : [$market], '@name' => $own['name'] ?? $told['name'] ?? null, '@state' => $own['state'] ?? $told['state'] ?? null,
            '@from' => $own['startDateTime'] ?? $told['startDateTime'] ?? null, '@to' => $own['endDateTime'] ?? $told['endDateTime'] ?? null, '@day' => $budgets['DAILY']['value'] ?? null, '@all' => $budgets['LIFETIME']['value'] ?? null,
            '@currency' => $budgets['DAILY']['currencyCode'] ?? $budgets['LIFETIME']['currencyCode'] ?? $budgets['MONTHLY']['currencyCode'] ?? null,
            '@bidding' => $own['optimizations']['bidSettings']['bidStrategy'] ?? $told['optimizations']['bidSettings']['bidStrategy'] ?? null,
        ] + $told;
    }
}
