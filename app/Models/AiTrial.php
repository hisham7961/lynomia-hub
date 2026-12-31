<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **نتيجةُ تجربة موظفٍ رقميٍّ على تمارين محفوظة.** يكتبها `App\Support\Ai\Workforce\TrialDesk` بعد أن تنتهي التجربة.
 *
 * @property string $id
 * @property string $deployment_id
 * @property string $version_id
 * @property int $total
 * @property int $passed
 * @property ?array $failed
 * @property string $set_digest
 * @property ?string $ran_by
 * @property ?\Illuminate\Support\Carbon $ran_at
 */
class AiTrial extends Model
{
    use HasUuid;

    protected $table = 'ai_trials';

    protected $guarded = ['id'];

    protected $casts = ['failed' => 'array', 'ran_at' => 'datetime'];
}
