<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * **سؤالُ قياسٍ على نموذج، وحكمُه.** نصُّ الجوابِ لا يُحفظ. ومعرّفُه `request_id` نداءاتِه في الدفتر.
 *
 * @property string $id
 * @property string $run_id
 * @property string $model_id
 * @property string $model_print
 * @property string $question
 * @property int $position
 * @property string $state
 * @property ?array<string, bool> $verdict
 * @property ?bool $passed
 * @property ?string $failure
 * @property ?int $cost_micro
 * @property ?int $ms
 * @property int $tries
 * @property ?\Illuminate\Support\Carbon $asked_at
 * @property-read ?AiModel $model
 */
class AiBenchmarkCase extends Model
{
    use HasUuid;

    protected $table = 'ai_benchmark_cases';

    protected $guarded = ['id'];

    protected $casts = ['position' => 'integer', 'verdict' => 'array', 'passed' => 'boolean', 'cost_micro' => 'integer', 'ms' => 'integer', 'tries' => 'integer', 'asked_at' => 'datetime'];

    /** @return BelongsTo<AiModel, $this> */
    public function model(): BelongsTo
    {
        $of = $this->belongsTo(AiModel::class, 'model_id');
        $of->withoutGlobalScope(SoftDeletingScope::class);   // المحذوفُ يُسمّى في نتيجتِه

        return $of;
    }
}
