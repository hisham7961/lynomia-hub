<?php

namespace App\Support\Fabric\Contracts;

/**
 * قاعدةٌ أخرى لمدّة بقاء نوعٍ، كقاعدة قانون. وأطولُها يسري. وسمُه `fabric.keeps`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/SaysHowLongToKeep.php
 */
interface SaysHowLongToKeep
{
    /** @return string رمزٌ يقول قاعدةُ من هي */
    public function whose(): string;

    /** @return ?int أيّام، أو null حيث لا تقول شيئاً عن هذا النوع */
    public function days(string $company, string $dataset): ?int;
}
