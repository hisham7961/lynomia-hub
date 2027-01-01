<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **مراجعةُ إنسانٍ مستقلٍّ لمسودةٍ كتبها موظفٌ رقميّ.** واحدةٌ لكلِّ جولة. يكتبها `App\Support\Ai\Workforce\Reviews` وحدَه.
 *
 * @property string $id
 * @property string $run_id
 * @property string $deployment_id
 * @property string $company_id
 * @property string $verdict
 * @property ?string $fault
 * @property ?string $note
 * @property string $reviewer_id
 * @property ?\Illuminate\Support\Carbon $reviewed_at
 */
class AiReview extends Model
{
    use HasUuid;

    protected $table = 'ai_reviews';

    protected $guarded = ['id'];

    protected $casts = ['reviewed_at' => 'datetime'];
}
