<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** سنةٌ أُعلن اكتمالُ قائمة عطلها، ومن أيّ مرجع */
class WorkYear extends Model
{
    use HasUuid;

    protected $guarded = ['id'];
}
