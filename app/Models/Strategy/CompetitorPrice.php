<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * سعرٌ رآه إنسانٌ في يومٍ وفي رابط. لا يُعدَّل ولا يُحذف: الخطأُ يُسحب بسببه ويبقى ظاهراً
 *
 * @property int $id
 * @property string $item_id
 * @property string $company_id
 * @property numeric-string $amount
 * @property string $currency
 * @property string $kind
 * @property string $tax
 * @property ?\Illuminate\Support\Carbon $starts_on
 * @property ?\Illuminate\Support\Carbon $ends_on
 * @property \Illuminate\Support\Carbon $seen_on
 * @property string $url
 * @property ?string $note
 * @property string $seen_by
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property ?string $withdrawn_by
 * @property ?string $withdrawn_why
 */
class CompetitorPrice extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['kind' => 'list', 'tax' => 'unknown'];

    protected $casts = ['amount' => 'decimal:3', 'starts_on' => 'date', 'ends_on' => 'date', 'seen_on' => 'date', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('withdrawn_at') !== null || array_diff(array_keys($m->getDirty()), ['withdrawn_at', 'withdrawn_by', 'withdrawn_why', 'updated_at'])) {
                throw new \LogicException('سعرُ المنافس لا يُعدَّل، بل يُسحب بسببه ويُكتب غيرُه');
            }
        });
        static::deleting(fn () => throw new \LogicException('سعرُ المنافس لا يُحذف'));
    }

    /** @return BelongsTo<CompetitorItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CompetitorItem::class, 'item_id');
    }
}
