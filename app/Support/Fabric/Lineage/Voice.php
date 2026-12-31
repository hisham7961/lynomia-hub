<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Contracts\Covered;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/** ما قاله مصدرٌ واحدٌ في رقمٍ لهذه الأيّام. مبالغُه بعملاتها، ولا تُجمع مع مبالغِ مصدرٍ آخر. */
final class Voice
{
    /**
     * @param  list<Money>  $amounts  مبلغٌ لكلِّ عملة
     * @param  ?CarbonImmutable  $takenAt  متى دخل آخرُ ما عُدّ هنا
     */
    public function __construct(
        public readonly string $source,
        public readonly string $name,
        public readonly string $provider,
        public readonly string $dataset,
        public readonly int $facts,
        public readonly array $amounts,
        public readonly ?CarbonImmutable $takenAt,
        public readonly Covered $covered,
    ) {}
}
