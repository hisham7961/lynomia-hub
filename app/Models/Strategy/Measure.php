<?php

namespace App\Models\Strategy;

/**
 * مؤشّرٌ ماليٌّ يُقرأ من محرّك المؤشّرات: الهدفُ مكتوبٌ والقيمةُ مقيسة
 *
 * @property string $metric
 * @property string $span
 * @property numeric-string $target
 * @property string $currency
 * @property ?string $why
 */
class Measure extends PlanPart
{
    protected $table = 'strategic_measures';

    protected $casts = ['target' => 'decimal:3'];
}
