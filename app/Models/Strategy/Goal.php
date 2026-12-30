<?php

namespace App\Models\Strategy;

/**
 * هدفٌ من `objectives` في الخطة، ومعه ما كان عليه يومَ أُرسلت
 *
 * @property string $objective_id
 * @property ?string $why
 * @property ?array<mixed> $pinned
 */
class Goal extends PlanPart
{
    protected $table = 'strategic_goals';

    protected $casts = ['pinned' => 'array'];
}
