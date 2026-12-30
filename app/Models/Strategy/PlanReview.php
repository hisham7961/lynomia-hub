<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * مراجعةٌ ليوم: أرقامُها كما كانت فيه. لا يُكتب بعدها إلا القرارُ الذي خرج منها
 *
 * @property string $id
 * @property string $plan_id
 * @property string $version_id
 * @property \Illuminate\Support\Carbon $on_day
 * @property array<mixed> $lines
 * @property ?string $note
 * @property ?\Illuminate\Support\Carbon $next_on
 * @property ?string $decision_id
 * @property string $reviewed_by
 */
class PlanReview extends Model
{
    use HasUuid;

    protected $table = 'strategic_reviews';

    protected $guarded = ['id'];

    protected $casts = ['on_day' => 'date', 'next_on' => 'date', 'lines' => 'array'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if (array_diff(array_keys($m->getDirty()), ['decision_id', 'updated_at']) || $m->getOriginal('decision_id') !== null) {
                throw new \LogicException('المراجعةُ المسجّلة لا تُعدَّل');
            }
        });
        static::deleting(fn () => throw new \LogicException('المراجعةُ لا تُحذف'));
    }
}
