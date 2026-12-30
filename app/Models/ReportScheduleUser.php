<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** مستلمُ تقريرٍ مجدول. الإدراجُ هنا لا يمنح حقّاً: يُفحص عند كلِّ إرسالٍ وعند الفتح */
class ReportScheduleUser extends Model
{
    use HasUuid;

    protected $table = 'report_schedule_people';

    protected $guarded = ['id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<ReportSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class);
    }
}
