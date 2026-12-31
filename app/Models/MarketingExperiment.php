<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** تجربة: خطّتُها قبل أن تبدأ، ثم ما عُدّ فيها. يكتبه `Support\Marketing\MarketDesk` وحدَه */
class MarketingExperiment extends Model
{
    use HasUuid;

    protected $table = 'marketing_experiments';

    protected $guarded = ['id'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'planned_until' => 'date', 'least_people' => 'integer', 'left_out_percent' => 'integer', 'shown_people' => 'integer', 'shown_results' => 'integer', 'out_people' => 'integer', 'out_results' => 'integer', 'lock_version' => 'integer', 'planned_at' => 'datetime', 'begun_at' => 'datetime', 'read_at' => 'datetime'];
}
