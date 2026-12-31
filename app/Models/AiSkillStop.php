<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **مهارةٌ موقوفةٌ لكلِّ الموظفين الرقميين في شركة.** قائمةٌ ما دام `lifted_at` فارغاً. يكتبها `App\Support\Ai\Workforce\SkillBook` وحدَه.
 *
 * @property string $id
 * @property string $company_id
 * @property string $skill_key
 * @property string $why
 * @property ?string $stopped_by
 * @property ?\Illuminate\Support\Carbon $stopped_at
 * @property ?\Illuminate\Support\Carbon $lifted_at
 */
class AiSkillStop extends Model
{
    use HasUuid;

    protected $table = 'ai_skill_stops';

    protected $guarded = ['id'];

    protected $casts = ['stopped_at' => 'datetime', 'lifted_at' => 'datetime'];
}
