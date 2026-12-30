<?php

namespace App\Models\Strategy;

/** مبادرة: ماذا نفعل، ومن المسؤول، وأيَّ هدفٍ تخدم */
class Initiative extends PlanPart
{
    protected $table = 'strategic_initiatives';

    protected $casts = ['starts_on' => 'date', 'due_on' => 'date', 'goals' => 'array', 'budget' => 'decimal:3'];
}
