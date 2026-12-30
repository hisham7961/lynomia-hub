<?php

namespace App\Support\Connect\Contracts;

/**
 * هل يجوز سؤالُ مزوّدٍ لشركةٍ الآن: القدرةُ مفعَّلةٌ فيها ولا إيقافَ قائم. تسأله البوّابةُ لشركة الحساب، والقارئُ لشركة
 * المصدر، في كلِّ مرّة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/SaysWhetherToRead.php
 */
interface SaysWhetherToRead
{
    /** @return string|null `off` أو `stopped`، أو null حيث يجوز */
    public function whyNot(string $company): ?string;
}
