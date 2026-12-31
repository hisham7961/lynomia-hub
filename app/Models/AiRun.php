<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * **جولةُ عملٍ على مهمّة** — المهمّةُ في `tasks`، وهذه ما فعله الموظفُ الرقميُّ فيها ومسودتُه. معرّفُها `correlation` كلفتِها.
 *
 * @property string $id
 * @property string $task_id
 * @property string $deployment_id
 * @property ?string $version_id
 * @property string $company_id
 * @property int $number
 * @property string $came_from
 * @property ?string $asked_by
 * @property ?string $period_key
 * @property ?string $flow_id
 * @property ?int $heard_until
 * @property string $state
 * @property ?string $why
 * @property ?string $note
 * @property ?string $lease
 * @property ?\Illuminate\Support\Carbon $lease_until
 * @property ?\Illuminate\Support\Carbon $not_before
 * @property int $rests
 * @property ?string $result
 * @property ?array $result_sources
 * @property ?string $caveat
 * @property ?string $read_digest
 * @property ?\Illuminate\Support\Carbon $figures_until
 * @property ?\Illuminate\Support\Carbon $finished_at
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $decision_note
 * @property ?string $mandate_id التفويضُ الذي أخذت منه مكانَها
 * @property ?string $fault نوعُ العيب في ما أُعيد (`Reviews::FAULTS`)
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property-read ?AiDeployment $deployment
 * @property-read ?Task $task
 */
class AiRun extends Model
{
    use HasUuid;

    /** ما زال للجولة شأن: لا جولةَ ثانيةً على المهمّة معها */
    public const OPEN = ['queued', 'running', 'held', 'blocked', 'review'];

    public const STATES = ['queued' => 'ينتظر دوره', 'running' => 'يعمل الآن', 'held' => 'موقوف', 'blocked' => 'تعذّر ويحتاج إنساناً', 'review' => 'مسودة تنتظر قرار إنسان',
        'accepted' => 'قُبلت', 'returned' => 'أُعيدت', 'stopped' => 'أُنهيت'];

    protected $table = 'ai_runs';

    protected $guarded = ['id'];

    protected $casts = ['number' => 'integer', 'rests' => 'integer', 'result' => 'encrypted', 'result_sources' => 'array',
        'lease_until' => 'datetime', 'not_before' => 'datetime', 'finished_at' => 'datetime', 'decided_at' => 'datetime', 'figures_until' => 'date'];

    protected $hidden = ['result', 'result_sources', 'lease', 'read_digest'];

    public function deployment(): BelongsTo
    {
        return $this->belongsTo(AiDeployment::class, 'deployment_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** بترتيب وقوعها @return HasMany<AiRunStep, $this> */
    public function steps(): HasMany
    {
        $of = $this->hasMany(AiRunStep::class, 'run_id');
        $of->orderBy('position');

        return $of;
    }
}
