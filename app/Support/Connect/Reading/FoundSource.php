<?php

namespace App\Support\Connect\Reading;

/**
 * شيءٌ واحدٌ وُجد في حساب كما يقوله المزوّد. لا يخصّ أحداً بعد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/FoundSource.php
 */
final readonly class FoundSource
{
    public function __construct(public string $kind, public string $key, public string $name, public ?string $currency, public ?string $zone, public ?bool $isTaxInside) {}
}
