<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** تمرينُ خطّةِ استمراريةٍ على النسخة التي كانت نافذةً يومَه */
class ContinuityExercise extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['day' => 'date', 'took_minutes' => 'integer', 'version_number' => 'integer'];
}
