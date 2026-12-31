<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **موظفٌ رقميٌّ سُئل عن قرارٍ أو دُعي إلى اجتماع.** يكتبه `App\Support\Ai\Workforce\Voices` وحدَه.
 *
 * @property string $id
 * @property string $module
 * @property string $record_id
 * @property string $company_id
 * @property string $session_id
 * @property ?int $round جولةُ القرار التي سُئل عنها
 * @property string $deployment_id
 * @property string $task_id
 * @property ?string $asked_by
 * @property ?string $question
 * @property \Illuminate\Support\Carbon $created_at
 */
class AiVoice extends Model
{
    use HasUuid;

    protected $table = 'ai_voices';

    protected $guarded = ['id'];

    protected $casts = ['round' => 'integer'];
}
