<?php

namespace App\Support\Connect\Contracts;

/**
 * يجمع شيئاً واحداً يقوله المزوّدُ في مواضعَ عدّة، قبل أن يخرّطه البيان. صفوفٌ تدخل وصفوفٌ تخرج.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/ShapesARow.php
 */
interface ShapesARow
{
    /**
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    public function shape(string $dataset, array $told): array;
}
