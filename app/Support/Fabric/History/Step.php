<?php

namespace App\Support\Fabric\History;

use Carbon\CarbonImmutable;

/**
 * من هذه اللحظة قيل الحقلُ هكذا. null = لم يُقَل، و`isGone` = لم يعد الشيءُ عند المصدر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/History/Step.php
 */
final class Step
{
    public function __construct(public readonly CarbonImmutable $at, public readonly mixed $value, public readonly bool $isGone, public readonly int $record, public readonly int $revision) {}
}
