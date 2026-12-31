<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;

/**
 * جوابٌ عن سؤالٍ من أسئلة سوق، بيومه ومصدره أو أساس افتراضه. لا يُعدَّل ولا يُحذف: الخطأُ يُسحب بسببه
 *
 * @property int $id
 * @property string $market_id
 * @property string $company_id
 * @property string $question
 * @property 'source'|'told'|'assumed' $kind
 * @property ?string $body
 * @property ?numeric-string $value
 * @property ?numeric-string $value_to
 * @property ?string $currency
 * @property ?string $counts
 * @property ?int $about_year
 * @property string $source
 * @property ?string $url
 * @property \Illuminate\Support\Carbon $seen_on
 * @property string $written_by
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property ?string $withdrawn_by
 * @property ?string $withdrawn_why
 */
class MarketFact extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['value' => 'decimal:6', 'value_to' => 'decimal:6', 'about_year' => 'integer', 'seen_on' => 'date', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('withdrawn_at') !== null || array_diff(array_keys($m->getDirty()), ['withdrawn_at', 'withdrawn_by', 'withdrawn_why', 'updated_at'])) {
                throw new \LogicException('ما كُتب عن السوق لا يُعدَّل، بل يُسحب بسببه ويُكتب غيرُه');
            }
        });
        static::deleting(fn () => throw new \LogicException('ما كُتب عن السوق لا يُحذف'));
    }
}
