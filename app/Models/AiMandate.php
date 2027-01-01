<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **تفويضُ المالك لموظفٍ رقميٍّ لا يعمل بلاه.** يكتبه `App\Support\Ai\Workforce\Mandates` وحدَه.
 *
 * @property string $id
 * @property string $deployment_id
 * @property string $version_id شروطُه يوم كُتب
 * @property string $company_id
 * @property string $goal
 * @property int $rounds
 * @property \Illuminate\Support\Carbon $ends_on
 * @property ?string $written_by
 * @property ?\Illuminate\Support\Carbon $written_at
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 */
class AiMandate extends Model
{
    use HasUuid;

    protected $table = 'ai_mandates';

    protected $guarded = ['id'];

    protected $casts = ['rounds' => 'integer', 'ends_on' => 'date', 'written_at' => 'datetime', 'withdrawn_at' => 'datetime'];
}
