<?php

namespace App\Support\Fabric\Contracts;

use Carbon\CarbonImmutable;

/**
 * حالتان لشيءٍ واحدٍ يعطيهما المصدرُ للحظةٍ واحدة. الأخيرةُ تقوم، والأخرى تبقى بجانبها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Contradiction.php
 */
final class Contradiction
{
    /** @param list<string> $fields ما لا تتّفقان عليه */
    public function __construct(
        public readonly string $company,
        public readonly string $source,
        public readonly string $dataset,
        public readonly string $key,
        public readonly CarbonImmutable $at,
        public readonly int $earlierRecord,
        public readonly int $laterRecord,
        public readonly array $fields,
    ) {}
}
