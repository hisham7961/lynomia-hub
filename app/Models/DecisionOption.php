<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** خيارٌ في جولة قرار، ومنها دائماً «ترك الأمور كما هي» */
class DecisionOption extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['is_nothing' => 'boolean', 'gain' => 'decimal:3', 'worst' => 'decimal:3', 'cash_need' => 'decimal:3'];

    protected static function booted(): void
    {
        $draftOnly = function (self $m) {
            if (DecisionRound::whereKey($m->round_id)->value('state') !== 'draft') {
                throw new \LogicException('خيارات جولةٍ معتمدة لا تُعدَّل');
            }
        };
        static::saving($draftOnly);
        static::deleting($draftOnly);
    }
}
