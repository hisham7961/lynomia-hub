<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** تقويمُ عملٍ لشركةٍ أو بلد: نهايةُ الأسبوع وقاعدةُ انتقال الموعد والعطل، كما كتبها المالك */
class WorkCalendar extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['weekend' => 'array'];

    public function daysOff(): HasMany
    {
        $all = $this->hasMany(WorkDayOff::class, 'calendar_id');
        $all->orderBy('day')->orderBy('id');

        return $all;
    }

    /** السنواتُ التي أُعلن اكتمالُ عطلها بمرجعها */
    public function years(): HasMany
    {
        $all = $this->hasMany(WorkYear::class, 'calendar_id');
        $all->orderBy('year')->orderBy('id');

        return $all;
    }
}
