<?php

namespace App\Support\Fabric\Contracts;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * أيّامٌ من يومٍ إلى يوم، وكلاهما فيها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Span.php
 */
final class Span
{
    public function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to)
    {
        if ($to->lessThan($from)) throw new InvalidArgumentException('مدّةٌ تنتهي قبل أن تبدأ');
    }
}
