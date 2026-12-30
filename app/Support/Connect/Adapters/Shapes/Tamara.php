<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * اعتراضٌ عند تمارا ينتهي `closed` أيّاً كان المحقّ. ومن هو يقف في كلمةٍ ثانية، ولا تُحسب إلا بعد الإغلاق.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Tamara.php
 */
final class Tamara implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $state = $told['claim_status'] ?? null;
        $end = $told['sub_status'] ?? '';

        return [[...$told, '@state' => $state === 'closed' && is_string($end) && $end !== '' ? $end : $state]];
    }
}
