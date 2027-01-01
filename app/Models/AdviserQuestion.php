<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** سؤالٌ وُجِّه إلى مستشارٍ وجوابُه، أو رأيٌ رفعه */
class AdviserQuestion extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['answered_at' => 'datetime', 'withdrawn_at' => 'datetime'];
}
