<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * ما كُتب عن ضريبةٍ في فترة. لا يُعدَّل: يُسحب بسببه ويُكتب غيرُه
 *
 * @property string $id
 * @property string $tax_id
 * @property string $kind
 * @property string $from_day
 * @property string $to_day
 * @property string $on_day
 * @property ?string $amount
 * @property string $source
 * @property ?string $document_id
 * @property string $made_by
 * @property ?string $live_key
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property ?string $withdraw_reason
 */
class EntityTaxRecord extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $r): void {
            $r->live_key = $r->withdrawn_at === null && ! in_array($r->kind, \App\Support\Law\Tax\Claim::MANY, true) ? implode(':', [$r->tax_id, $r->kind, substr($r->from_day, 0, 10), substr($r->to_day, 0, 10)]) : null;
        });
        static::updating(function (self $r) {
            if ($r->getOriginal('withdrawn_at') !== null || array_diff(array_keys($r->getDirty()), ['withdrawn_by', 'withdrawn_at', 'withdraw_reason', 'live_key', 'updated_at'])) throw new \LogicException('ما كُتب عن ضريبةٍ لا يُعدَّل، بل يُسحب');
        });
        static::deleting(fn () => throw new \LogicException('ما كُتب عن ضريبةٍ لا يُحذف'));
    }
}
