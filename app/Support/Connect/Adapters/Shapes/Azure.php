<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * أزور تقول الكلفةَ جدولاً: أسماءُ الأعمدة مرّة، ثم صفوفُ قيمٍ بترتيبها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Azure.php
 */
final class Azure implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        $names = array_column((array) ($told['columns'] ?? []), 'name');
        $rows = [];

        foreach ((array) ($told['rows'] ?? []) as $values) {
            // صفٌّ ليس من هذا الجدول يمضي بلا اسمٍ فيُنحّى علناً.
            $row = is_array($values) && count($values) === count($names) ? array_combine($names, $values) : ['ServiceName' => 'No row of this table'];
            // السوقُ وبعضُ المشتريات تقف هناك بلا خدمة.
            $row['service'] = ($row['ServiceName'] ?? '') === '' ? 'Unassigned' : $row['ServiceName'];
            $row['category'] = ByName::of($row['service']);
            $rows[] = $row;
        }

        return $rows;
    }
}
