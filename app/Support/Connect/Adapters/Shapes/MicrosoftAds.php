<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * ما تقوله مايكروسوفت عن ميزانيّة حملة: رقمٌ واحد، وبجانبه أهو ليومٍ أم للوقت كلِّه أم مشتركٌ مع غيرها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/MicrosoftAds.php
 */
final class MicrosoftAds implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        // كلُّ حملةٍ تشترك في واحدةٍ تُقال لها كلُّها، فتُحسب بعدد الحملات.
        $isShared = (int) ($told['BudgetId'] ?? 0) !== 0;
        $isOfADay = str_starts_with((string) ($told['BudgetType'] ?? ''), 'DailyBudget');

        return [$told + [
            '@of_a_day' => $isOfADay && ! $isShared ? $told['DailyBudget'] ?? null : null,
            '@of_all' => ($told['BudgetType'] ?? null) === 'LifetimeBudgetStandard' && ! $isShared ? $told['DailyBudget'] ?? null : null,
        ]];
    }
}
