<?php

namespace App\Support\Fabric\Lineage;

use Carbon\CarbonImmutable;

/**
 * من رقمٍ إلى ما قاله مصدر: قاعدتُه، ومن سُئل، والسجلّاتُ نفسُها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Lineage/Trace.php
 */
final class Trace
{
    /**
     * @param  list<array{record: int, source: string, dataset: string, key: string, number: ?string, day: ?string, amount: ?string, currency: ?string, state: ?string, states: int, seen_at: ?CarbonImmutable, taken_at: ?CarbonImmutable, read_by: ?string, version: ?int, mode: ?string, run: ?string}>  $records
     */
    public function __construct(public readonly FigureReference $of, public readonly FigureTold $figure, public readonly array $records, public readonly int $page, public readonly int $pages, public readonly int $all) {}
}
