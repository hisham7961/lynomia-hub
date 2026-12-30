<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** موعدُ تقريرٍ محفوظ ومستلموه. الإرسالُ في `App\Support\Reports\Schedule\ReportDispatch` */
class ReportSchedule extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean', 'day' => 'integer', 'hour' => 'integer', 'failures' => 'integer', 'since' => 'datetime', 'last_run_at' => 'datetime'];

    /** @return BelongsTo<SavedView, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(SavedView::class, 'saved_view_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<ReportScheduleUser, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(ReportScheduleUser::class, 'schedule_id');
    }

    /** @return HasMany<ReportDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(ReportDelivery::class, 'schedule_id');
    }
}
