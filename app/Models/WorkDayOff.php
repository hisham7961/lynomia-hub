<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** يومُ عطلةٍ باسمه في تقويمٍ واحد */
class WorkDayOff extends Model
{
    use HasUuid;

    protected $table = 'work_days_off';

    protected $guarded = ['id'];

    protected $casts = ['day' => 'date'];
}
