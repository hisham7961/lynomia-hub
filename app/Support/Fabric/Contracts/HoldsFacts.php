<?php

namespace App\Support\Fabric\Contracts;

/**
 * شيءٌ يقوم على هذه الحقائق، فلا تزيلها مدّةُ حفظ: حالةُ مطابقةٍ مفتوحة مثلاً. وسمُه `fabric.holds`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/HoldsFacts.php
 */
interface HoldsFacts
{
    /** @return string رمزُ السبب كما يُكتب في التدقيق */
    public function why(): string;

    /**
     * @param  list<array{id: int, source: string, key: string, day: string}>  $facts
     * @return list<int> أرقامُ ما يجب أن يبقى
     */
    public function among(string $company, string $dataset, array $facts): array;
}
