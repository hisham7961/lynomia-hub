<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** نقدٌ محجوزٌ لا يُعدّ متاحاً. يكتبه `Metrics\Books\HeldCash` وحدَه */
class CashHold extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:3', 'from_day' => 'date', 'until_day' => 'date', 'ended_at' => 'datetime'];
}
