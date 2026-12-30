<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * **جولةُ قياسٍ للنماذج** بدأها المالكُ بميزانيّةٍ أعلنها. معرّفُها `correlation` كلفتِها في الدفتر.
 *
 * @property string $id
 * @property ?string $started_by
 * @property string $questions_version
 * @property int $budget_micro
 * @property ?int $spent_micro
 * @property string $state
 * @property ?string $why
 * @property ?\Illuminate\Support\Carbon $finished_at
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class AiBenchmarkRun extends Model
{
    use HasUuid;

    /** ما زال لها شأن: تعمل، أو تنتظر ميزانيّةً أعلى */
    public const OPEN = ['running', 'budget'];

    public const STATES = ['running' => 'يعمل', 'budget' => 'توقف عند الميزانية', 'stopped' => 'أُوقف', 'done' => 'اكتمل'];

    protected $table = 'ai_benchmark_runs';

    protected $guarded = ['id'];

    protected $casts = ['budget_micro' => 'integer', 'spent_micro' => 'integer', 'finished_at' => 'datetime'];

    /** الأحدثُ أوّلاً: هي وحدَها ما يُبنى عليه اقتراح */
    public static function latestOne(): ?self
    {
        return self::recent(1)->first();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, self> */
    public static function recent(int $n): \Illuminate\Database\Eloquent\Collection
    {
        $q = AiBenchmarkRun::query();
        $q->orderByDesc('created_at')->orderByDesc('id')->limit($n);

        return $q->get();
    }

    /** @return HasMany<AiBenchmarkCase, $this> */
    public function cases(): HasMany
    {
        $of = $this->hasMany(AiBenchmarkCase::class, 'run_id');
        $of->orderBy('position')->orderBy('id');

        return $of;
    }
}
