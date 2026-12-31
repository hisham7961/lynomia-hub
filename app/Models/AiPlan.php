<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * **طلبٌ واحدٌ وخطتُه.** يكتبه `App\Support\Ai\Workforce\Plans` وحدَه، والعملُ مهامُّ في `tasks`.
 *
 * @property string $id
 * @property string $company_id
 * @property string $asked_by
 * @property string $request
 * @property ?string $playbook
 * @property ?int $playbook_version
 * @property ?string $chosen_by
 * @property string $state
 * @property ?\Illuminate\Support\Carbon $model_asked_at
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property-read ?Company $company
 * @property-read ?User $asker
 */
class AiPlan extends Model
{
    use HasUuid;

    protected $table = 'ai_plans';

    protected $guarded = ['id'];

    protected $casts = ['model_asked_at' => 'datetime', 'given_at' => 'datetime', 'playbook_version' => 'integer'];

    public function steps(): HasMany
    {
        $of = $this->hasMany(AiPlanStep::class, 'plan_id');
        $of->orderBy('position');

        return $of;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }
}
