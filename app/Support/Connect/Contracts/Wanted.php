<?php

namespace App\Support\Connect\Contracts;

use App\Support\Fabric\Contracts\Span;
use Carbon\CarbonImmutable;

/**
 * ما يُراد من نوع: من مؤشّرٍ أو لحظةٍ فصاعداً، أو أيّامٌ بعينها، أو شيءٌ واحدٌ بمفتاحه. و`readAt` اللحظةُ التي تُحسب بها
 * القراءةُ كلُّها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/Wanted.php
 */
final readonly class Wanted
{
    /** @param  array<string, mixed>|null  $cursor  كما أعطاه القارئُ مع آخر صفحة */
    public function __construct(public string $mode, public ?CarbonImmutable $since = null, public ?Span $days = null, public ?array $cursor = null, public ?string $key = null, public ?int $mostRows = null, public ?CarbonImmutable $readAt = null) {}

    public function countedAs(CarbonImmutable $moment): self
    {
        return new self($this->mode, $this->since, $this->days, $this->cursor, $this->key, $this->mostRows, $moment);
    }
}
