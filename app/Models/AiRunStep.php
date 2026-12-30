<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * **خطوةٌ في جولة** — تُكتب قبل أن تقع، فعاملٌ مات في منتصفها يترك دليلَه. ومعرّفُها `request_id` ندائِها في دفتر الاستهلاك.
 *
 * @property string $id
 * @property string $run_id
 * @property int $position
 * @property string $kind
 * @property string $act
 * @property ?string $skill
 * @property ?array $args
 * @property string $state
 * @property ?string $why
 * @property ?array $result
 * @property ?string $version_id
 * @property ?\Illuminate\Support\Carbon $done_at
 */
class AiRunStep extends Model
{
    use HasUuid;

    protected $table = 'ai_run_steps';

    protected $guarded = [];

    protected $casts = ['position' => 'integer', 'args' => 'array', 'result' => 'encrypted:array', 'started_at' => 'datetime', 'done_at' => 'datetime'];

    protected $hidden = ['result'];
}
