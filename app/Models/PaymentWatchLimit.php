<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** المبلغُ الذي يريد المالكُ أن يعرف بكلِّ دفعةٍ تصل إلى الشركة وتبلغه */
class PaymentWatchLimit extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'string'];
}
