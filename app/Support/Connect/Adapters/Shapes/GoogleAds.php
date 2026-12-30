<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * ما تقوله إعلاناتُ جوجل عن حملةٍ وإعلان، حيث يقول موضعٌ واحدٌ شيئاً آخر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/GoogleAds.php
 */
final class GoogleAds implements ShapesARow
{
    /** نصٌّ أو قائمةٌ منه، بحسب نوع الإعلان. */
    private const HEADLINES = ['responsiveSearchAd', 'responsiveDisplayAd', 'demandGenMultiAssetAd', 'demandGenVideoResponsiveAd', 'videoResponsiveAd'];

    public function shape(string $dataset, array $told): array
    {
        return [$told + match ($dataset) {
            'campaigns' => self::budget((array) ($told['campaignBudget'] ?? [])),
            'creatives' => self::words((array) ($told['adGroupAd']['ad'] ?? [])),
            default => [],
        }];
    }

    /**
     * ميزانيّةٌ تشترك فيها حملاتٌ ليست لأيٍّ منها: لو قيلت مع كلٍّ لجُمعت بعددها.
     *
     * @param  array<string, mixed>  $budget
     * @return array<string, mixed>
     */
    private static function budget(array $budget): array
    {
        $isItsOwn = ($budget['explicitlyShared'] ?? false) !== true;

        return [
            '@budget_day' => $isItsOwn && ($budget['period'] ?? null) === 'DAILY' ? $budget['amountMicros'] ?? null : null,
            '@budget_all' => $isItsOwn && ($budget['period'] ?? null) === 'CUSTOM_PERIOD' ? $budget['totalAmountMicros'] ?? null : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $ad
     * @return array<string, mixed>
     */
    private static function words(array $ad): array
    {
        $headline = null;

        foreach (self::HEADLINES as $kind) {
            $headline ??= $ad[$kind]['headlines'][0]['text'] ?? null;
        }

        return ['@headline' => $headline, '@path' => Landing::path($ad['finalUrls'][0] ?? null)];
    }
}
