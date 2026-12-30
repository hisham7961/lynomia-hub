<?php

namespace App\Models\Strategy;

/** بندُ تحليل: قوّةٌ أو ضعفٌ أو فرصةٌ أو تهديد، أو عاملٌ من خارج الشركة */
class Point extends PlanPart
{
    protected $table = 'strategic_points';

    protected $casts = ['suggested' => 'boolean', 'by_ai' => 'boolean'];
}
