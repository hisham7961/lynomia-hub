<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** نسخةٌ من أوزان معايير: يقترحها شخصٌ ويعتمدها آخر، وما سبقها يبقى */
class ScoreWeight extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['weights' => 'array', 'least_coverage' => 'decimal:2', 'decided_at' => 'datetime'];
}
