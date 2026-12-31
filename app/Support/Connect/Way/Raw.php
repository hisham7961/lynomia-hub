<?php

namespace App\Support\Connect\Way;

/**
 * ما جاء على الخطّ قبل أن يحكم عليه أحد. بلا متنٍ = كان أكبرَ من سقفه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Raw.php
 */
final readonly class Raw
{
    /** @param  array<string, string>  $headers  بأحرفٍ صغيرة */
    public function __construct(public int $status, public array $headers, public ?string $body, public int $ms) {}

    public function header(?string $name): ?string
    {
        return $name === null ? null : ($this->headers[strtolower($name)] ?? null);
    }
}
