<?php

namespace App\Models\Strategy;

use App\Models\User;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** نسخةٌ من الخطة. بعد إرسالها لا يتغيّر فيها إلا حالُها وقرارُها */
class PlanVersion extends Model
{
    use HasUuid;

    protected $table = 'strategic_plan_versions';

    protected $guarded = ['id'];

    protected $attributes = ['version' => 1, 'state' => 'draft'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'writers' => 'array', 'submitted_at' => 'datetime', 'decided_at' => 'datetime'];

    private const AFTER = ['state', 'submitted_by', 'submitted_at', 'decided_by', 'decided_at', 'decided_note', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('state') !== 'draft' && array_diff(array_keys($m->getDirty()), self::AFTER)) {
                throw new \LogicException('نسخةٌ مرسلةٌ أو معتمدة لا تُعدَّل');
            }
            if (in_array($m->getOriginal('state'), ['in_force', 'replaced'], true) && $m->state === 'draft') {
                throw new \LogicException('نسخةٌ معتمدة لا تعود مسودة');
            }
        });
        static::deleting(fn () => throw new \LogicException('نسخةُ الخطة لا تُحذف'));
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function points(): HasMany
    {
        return $this->parts(Point::class);
    }

    public function goals(): HasMany
    {
        return $this->parts(Goal::class);
    }

    public function measures(): HasMany
    {
        return $this->parts(Measure::class);
    }

    public function initiatives(): HasMany
    {
        return $this->parts(Initiative::class);
    }

    private function parts(string $class): HasMany
    {
        $many = $this->hasMany($class, 'version_id');
        $many->orderBy('pos')->orderBy('id');

        return $many;
    }
}
