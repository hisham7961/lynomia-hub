<?php

namespace App\Support\Fabric\Contracts;

use App\Models\User;
use App\Support\Fabric\Lineage\FigureReference;
use App\Support\Fabric\Lineage\FigureTold;

/**
 * يحسب رقماً لقارئٍ ويقول على أيِّ حقائق قام. مخزنُ الحقائق يحفظها ولا يعرف رقماً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/KnowsFigures.php
 */
interface KnowsFigures
{
    /** null = لا رقمَ بهذا الاسم لهذا القارئ */
    public function told(FigureReference $of, User $reader): ?FigureTold;
}
