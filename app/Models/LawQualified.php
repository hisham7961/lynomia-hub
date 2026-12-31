<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * شخصٌ سُجِّل ترخيصُه لمراجعة قواعد دولة. لا يوقّع قاعدةً غيرُه
 *
 * @property string $id
 * @property string $user_id
 * @property string $country
 * @property string $title
 * @property string $body
 * @property string $licence_no
 * @property \Illuminate\Support\Carbon $starts_on
 * @property ?\Illuminate\Support\Carbon $ends_on
 * @property ?string $recorded_by
 * @property ?\Illuminate\Support\Carbon $revoked_at
 * @property ?string $revoked_by
 * @property ?string $revoked_reason
 * @property-read ?User $user
 */
class LawQualified extends Model
{
    use HasUuid;

    protected $table = 'law_qualified';

    protected $guarded = ['id'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'revoked_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('التأهيلُ لا يُحذف، بل يُسحب بسببه'));
    }

    public function scopeStanding($q, ?string $day = null)
    {
        $day ??= today()->toDateString();

        return $q->whereNull('revoked_at')->whereDate('starts_on', '<=', $day)->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
