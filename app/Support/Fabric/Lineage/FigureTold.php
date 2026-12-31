<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Metrics\MetricDefinition;
use Closure;

/**
 * رقمٌ كما يعرفه من يحسبه: تعريفُه، ومن قاله، وأيُّ الحقائق فيه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Lineage/FigureTold.php
 */
final class FigureTold
{
    /**
     * @param  list<Voice>  $voices
     * @param  Closure(int $page, int $size): array{all: int, rows: list<array{record: int, source: string, dataset: string, key: string, number: ?string, day: ?string, amount: ?string, currency: ?string, state: ?string}>}  $facts
     * @param  ?Together  $together  ما يُجمع منهم. null = سُئل عن مصدرٍ بعينه
     */
    public function __construct(public readonly MetricDefinition $figure, public readonly array $voices, public readonly Closure $facts, public readonly ?Together $together = null) {}
}
