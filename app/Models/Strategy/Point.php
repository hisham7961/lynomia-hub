<?php

namespace App\Models\Strategy;

/**
 * بندُ تحليل: قوّةٌ أو ضعفٌ أو فرصةٌ أو تهديد، أو عاملٌ من خارج الشركة
 *
 * @property string $kind
 * @property string $place
 * @property string $text
 * @property bool $suggested
 * @property ?string $accepted_by
 * @property bool $by_ai
 * @property ?array<mixed> $pinned
 */
class Point extends PlanPart
{
    protected $table = 'strategic_points';

    protected $casts = ['suggested' => 'boolean', 'by_ai' => 'boolean', 'pinned' => 'array'];
}
