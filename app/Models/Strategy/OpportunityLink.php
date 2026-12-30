<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * ما صارت إليه الفرصة: مبادرةٌ أو قرار، مرةً واحدة لكلٍّ منهما. والمشروعُ في `ideas.project_id`
 *
 * @property string $id
 * @property string $idea_id
 * @property string $kind
 * @property ?string $plan_id
 * @property string $target_id
 * @property ?string $made_by
 */
class OpportunityLink extends Model
{
    use HasUuid;

    protected $guarded = ['id'];
}
