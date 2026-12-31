<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * شركةٌ في مجموعةٍ من يومٍ إلى يوم. لا تُعدَّل: تُنهى أو تُسحب، ويبقى صفُّها
 *
 * @property string $id
 * @property string $group_id
 * @property string $company_id
 * @property bool $is_head
 * @property string $from_day
 * @property ?string $to_day
 * @property ?string $basis
 * @property string $added_by
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 *
 * @method static Builder<self> during(string $from, string $to)
 */
class CompanyGroupMember extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['is_head' => 'boolean', 'ended_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if (array_diff(array_keys($m->getDirty()), ['to_day', 'ended_by', 'ended_at', 'end_reason', 'withdrawn_by', 'withdrawn_at', 'withdraw_reason', 'updated_at'])) throw new \LogicException('العضويةُ لا تُعدَّل، بل تُنهى أو تُسحب');
        });
        static::deleting(fn () => throw new \LogicException('العضويةُ لا تُحذف'));
    }

    public function from(): string
    {
        return substr((string) $this->from_day, 0, 10);
    }

    public function to(): ?string
    {
        return $this->to_day === null ? null : substr((string) $this->to_day, 0, 10);
    }

    /** ما كان فيها يومٌ من هذه الأيّام @param Builder<self> $q */
    public function scopeDuring(Builder $q, string $from, string $to): void
    {
        $q->whereDate('from_day', '<=', $to)->where(fn ($w) => $w->whereNull('to_day')->orWhereDate('to_day', '>=', $from));
    }
}
