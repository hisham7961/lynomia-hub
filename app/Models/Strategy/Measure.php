<?php

namespace App\Models\Strategy;

/** مؤشّرٌ ماليٌّ يُقرأ من محرّك المؤشّرات: الهدفُ مكتوبٌ والقيمةُ مقيسة */
class Measure extends PlanPart
{
    protected $table = 'strategic_measures';

    protected $casts = ['target' => 'decimal:3'];
}
