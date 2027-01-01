<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ارتباطُ مستشارٍ من خارج المنشأة بموضوعٍ واحد. يكتبه `Law\Advisers\AdviserDesk` وحدَه، ولا يُمحى */
class AdviserEngagement extends Model
{
    use HasUuid;

    public const STATES = ['asked' => 'ينتظر من يعتمده', 'standing' => 'قائم', 'refused' => 'رُدّ', 'ended' => 'أُنهي'];

    public const DISCIPLINES = ['lawyer' => 'محامٍ', 'accountant' => 'محاسب', 'auditor' => 'مدقق', 'other' => 'مستشارٌ آخر'];

    protected $guarded = ['id'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'decided_at' => 'datetime', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('ارتباطُ المستشار يُنهى ولا يُحذف'));
    }

    /** القائمُ اليوم بأيّامه وحالِه. وما سواهما (القدرة، والموضوع، والشركة) يسأله `AdviserRoom` */
    public function scopeStanding($q)
    {
        $today = today()->toDateString();

        return $q->where('state', 'standing')->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today);
    }

    public function stands(): bool
    {
        return $this->state === 'standing' && ! $this->starts_on->isFuture() && ! $this->ends_on->lt(today());
    }

    /** انتهى: أنهاه أحدٌ أو مضى آخرُ أيّامه */
    public function isOver(): bool
    {
        return in_array($this->state, ['ended', 'refused'], true) || $this->ends_on->lt(today());
    }

    /** @return HasMany<AdviserShare, $this> */
    public function shares(): HasMany
    {
        $all = $this->hasMany(AdviserShare::class, 'engagement_id');
        $all->orderBy('created_at')->orderBy('id');

        return $all;
    }

    /** @return HasMany<AdviserQuestion, $this> */
    public function questions(): HasMany
    {
        $all = $this->hasMany(AdviserQuestion::class, 'engagement_id');
        $all->orderBy('created_at')->orderBy('id');

        return $all;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
