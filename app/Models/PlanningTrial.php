<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** تجربةُ «ماذا لو» محفوظةٌ باسمها لصاحبها: مقابضُها لا ناتجُها */
class PlanningTrial extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['levers' => 'array'];
}
