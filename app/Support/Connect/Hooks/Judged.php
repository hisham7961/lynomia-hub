<?php

namespace App\Support\Connect\Hooks;

use App\Models\Connect\ConnectHookRefusal;
use Carbon\CarbonImmutable;

/**
 * هل وقّع الرسالةَ من يحمل السرّ، ولأيِّ لحظة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Hooks/Judged.php
 */
final readonly class Judged
{
    /** @param  ?string  $why  سببٌ من {@see ConnectHookRefusal}، أو null حيث يجوز أن تدخل */
    public function __construct(public ?string $why, public ?CarbonImmutable $saidAt = null, public ?int $offBy = null) {}
}
