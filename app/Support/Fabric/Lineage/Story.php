<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Contracts\Reference;

/** حالاتُ شيءٍ واحدٍ، آخرُ ما عُرف أوّلاً */
final class Story
{
    /** @param list<State> $states */
    public function __construct(public readonly Reference $thing, public readonly string $company, public readonly array $states, public readonly int $page, public readonly int $pages, public readonly int $all) {}
}
