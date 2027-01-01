<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * خطوةٌ أُسندت أو لم يأخذها أحد. تُكتب ساعةَ الإسناد وحدَها.
 *
 * @property string $id
 * @property string $plan_id
 * @property int $position
 * @property string $title
 * @property string $skill
 * @property ?array<string, string> $args
 * @property ?string $deployment_id
 * @property ?string $task_id
 * @property ?string $why
 */
class AiPlanStep extends Model
{
    use HasUuid;

    protected $table = 'ai_plan_steps';

    protected $guarded = ['id'];

    protected $casts = ['args' => 'array', 'position' => 'integer'];
}
