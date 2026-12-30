<?php

namespace App\Models\Strategy;

/**
 * مبادرة: ماذا نفعل، ومن المسؤول، وأيَّ هدفٍ تخدم
 *
 * @property string $name
 * @property ?string $what
 * @property ?string $person_id
 * @property ?\Illuminate\Support\Carbon $starts_on
 * @property ?\Illuminate\Support\Carbon $due_on
 * @property ?array<mixed> $goals
 * @property ?numeric-string $budget
 * @property ?string $currency
 */
class Initiative extends PlanPart
{
    protected $table = 'strategic_initiatives';

    protected $casts = ['starts_on' => 'date', 'due_on' => 'date', 'goals' => 'array', 'budget' => 'decimal:3'];
}
