<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** الحدُّ الذي لا يريد المالكُ أن ينزل النقدُ عنه في شركة */
class PlanningCashFloor extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'string'];
}
