<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** تشغيلٌ واحدٌ لمسارٍ على سجلّ — يكتبه `FlowRunner` وحدَه، وتقرؤه شاشةُ المسارات والجوال */
class FlowRun extends Model
{
    protected $table = 'flow_runs';
    protected $guarded = ['id'];
    public const UPDATED_AT = null;

    protected $casts = ['steps' => 'array', 'created_at' => 'datetime'];
}
