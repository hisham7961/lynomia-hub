<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Contracts\Span;

/** نوعٌ من المطابقة: يضع طرفيه جنباً إلى جنب لأيّام، ولا يحكم ولا يكتب */
interface Compares
{
    /** من `ReconciliationCase::KINDS` */
    public function kind(): string;

    /** أفي هذه الشركة طرفان لهذا النوع؟ بلا أحدهما لا يُنظر، ولا تُمسّ حالةٌ قائمة */
    public function applies(string $company): bool;

    /** الطرفُ الذي قد يتأخّر (`HowFar`) */
    public function waitsFor(): string;

    /**
     * ما لا يتساوى طرفاه في هذه الأيّام، ومعه كلُّ ما له حالةٌ ولو تساويا.
     *
     * @return list<Found>
     */
    public function found(string $company, Span $days): array;

    /**
     * حالاتٌ في هذه الأيّام لم تُغلق ولم يجدها `found` (ويُسأل بعده): `agreed` حيث وُجد الطرفُ الآخر، و`gone` حيث لم يبقَ ما
     * يُقارَن، ويومٌ حيث انتقل الشيءُ إليه فيُنظر فيه هناك.
     *
     * @param  list<ReconciliationCase>  $cases
     * @return array<int, string> برقم الحالة
     */
    public function over(string $company, Span $days, array $cases): array;

    /** ما ينتظر في حالةِ يومٍ من مصدر @return list<Sale> */
    public function waiting(string $company, string $source, string $day, string $currency): array;
}
