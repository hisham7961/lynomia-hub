<?php

namespace App\Support\Connect\Contracts;

use App\Models\Connect\ConnectSource;
use Generator;

/**
 * يقرأ نوعاً من مصدرٍ ببيانه صفحةً صفحة. وقارئُ الإجابات المصنوعة يجيب بالطريقة نفسها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/ReadsASource.php
 */
interface ReadsASource
{
    /**
     * @return Generator<int, Page>
     * @throws Refused
     */
    public function pages(ConnectSource $source, string $dataset, Wanted $wanted): Generator;
}
