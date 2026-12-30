<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * حسابٌ يقول مزوّدُه أنواعَ رصيدٍ جنباً إلى جنبٍ في صفٍّ واحد: يصير كلٌّ صفّاً. والمواضعُ مواضعُ المزوّد، بكلمتنا للنوع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Holdings.php
 */
final class Holdings implements ShapesARow
{
    /** @param  array<string, string>  $kinds */
    public function __construct(private readonly array $kinds) {}

    public function shape(string $dataset, array $told): array
    {
        if ($dataset !== 'balances') {
            return [$told];
        }

        $rows = [];

        foreach ($this->kinds as $kind => $place) {
            // ما لم يُقل ليس صفراً.
            if (($told[$place] ?? null) !== null) {
                $rows[] = [...$told, '@kind' => $kind, '@amount' => $told[$place]];
            }
        }

        return $rows === [] ? [$told] : $rows;
    }
}
