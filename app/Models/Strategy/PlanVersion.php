<?php

namespace App\Models\Strategy;

use App\Models\User;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * نسخةٌ من الخطة. بعد إرسالها لا يتغيّر فيها إلا حالُها وقرارُها
 *
 * @property string $id
 * @property string $plan_id
 * @property int $version
 * @property ?int $base_version
 * @property string $state
 * @property \Illuminate\Support\Carbon $starts_on
 * @property \Illuminate\Support\Carbon $ends_on
 * @property ?string $owner_id
 * @property ?string $aim
 * @property ?string $because
 * @property ?string $trade_off
 * @property ?array<mixed> $writers
 * @property ?string $submitted_by
 * @property ?\Illuminate\Support\Carbon $submitted_at
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $decided_note
 * @property-read Plan $plan
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Point> $points
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Goal> $goals
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Measure> $measures
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Initiative> $initiatives
 * @property-read ?User $owner
 */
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
            if (in_array($m->getOriginal('state'), ['in_force', 'replaced', 'cancelled'], true) && $m->state === 'draft') {
                throw new \LogicException('نسخةٌ معتمدة أو ملغاة لا تعود مسودة');
            }
        });
        static::deleting(fn () => throw new \LogicException('نسخةُ الخطة لا تُحذف'));
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<Point, $this> */
    public function points(): HasMany
    {
        return $this->parts(Point::class);
    }

    /** @return HasMany<Goal, $this> */
    public function goals(): HasMany
    {
        return $this->parts(Goal::class);
    }

    /** @return HasMany<Measure, $this> */
    public function measures(): HasMany
    {
        return $this->parts(Measure::class);
    }

    /** @return HasMany<Initiative, $this> */
    public function initiatives(): HasMany
    {
        return $this->parts(Initiative::class);
    }

    /**
     * @template T of PlanPart
     *
     * @param  class-string<T>  $class
     * @return HasMany<T, $this>
     */
    private function parts(string $class): HasMany
    {
        $many = $this->hasMany($class, 'version_id');
        $many->orderBy('pos')->orderBy('id');

        return $many;
    }
}
