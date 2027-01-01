<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** ورقةٌ واحدةٌ سُلِّمت إلى مستشار. تُسحب ولا تُمحى */
class AdviserShare extends Model
{
    use HasUuid;

    public const STATES = ['asked' => 'تنتظر من يعتمدها', 'standing' => 'عنده', 'refused' => 'رُدّت', 'taken' => 'سُحبت'];

    protected $guarded = ['id'];

    protected $casts = ['may_download' => 'boolean', 'may_read' => 'boolean', 'is_privileged' => 'boolean', 'decided_at' => 'datetime', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('الورقةُ المسلَّمة تُسحب ولا يُمحى أثرُها'));
    }
}
