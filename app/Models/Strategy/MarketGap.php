<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * فجوةٌ في سوق: وجدها Hub فقال فيها إنسانٌ كلمتَه، أو كتبها إنسان
 *
 * @property string $id
 * @property string $company_id
 * @property string $market_id
 * @property ?string $found_key
 * @property string $kind
 * @property string $said
 * @property ?string $offer
 * @property string $source
 * @property ?string $url
 * @property \Illuminate\Support\Carbon $seen_on
 * @property 'kept'|'refused'|'over' $state
 * @property ?string $why
 * @property string $made_by
 * @property ?string $closed_by
 * @property ?\Illuminate\Support\Carbon $closed_at
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class MarketGap extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['seen_on' => 'date', 'closed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('فجوةُ السوق لا تُحذف'));
    }
}
