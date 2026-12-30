<?php

namespace App\Support\Connect\Contracts;

use App\Models\Connect\ConnectSource;

/**
 * عن أيِّ أرقامٍ يُسأل مصدرٌ لا يعطي شيئاً من نفسه: شركةُ الشحن لا تخبر عن طردٍ إلا من يسمّيه. والأرقامُ ممّا قيل للشركة
 * في متاجرها وأنظمتها وملفّاتها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/KnowsTheNumbers.php
 */
interface KnowsTheNumbers
{
    /**
     * ما زال مفتوحاً أو أُغلق للتوّ، بترتيب نصّه، ممّا بعد `$after`.
     *
     * @return list<string>
     */
    public function toAsk(ConnectSource $source, WhichNumbers $which, ?string $after, int $most): array;

    /** هل تعرف الشركةُ رقماً واحداً لهذا المصدر، مفتوحاً أو لا. */
    public function hasAny(ConnectSource $source, WhichNumbers $which): bool;
}
