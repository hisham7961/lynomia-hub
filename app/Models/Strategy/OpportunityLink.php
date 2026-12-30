<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** ما صارت إليه الفرصة: مبادرةٌ أو قرار، مرةً واحدة لكلٍّ منهما. والمشروعُ في `ideas.project_id` */
class OpportunityLink extends Model
{
    use HasUuid;

    protected $guarded = ['id'];
}
