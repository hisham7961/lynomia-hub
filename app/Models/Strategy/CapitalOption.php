<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * خيارٌ لوضع مال. أرقامُه لا تُعدَّل: يُغلق ويُكتب غيرُه، فما قُرّر فيه هو ما كان مكتوباً
 *
 * @property string $id
 * @property string $company_id
 * @property string $act
 * @property string $title
 * @property ?string $what
 * @property string $currency
 * @property string $need
 * @property ?string $yearly_return
 * @property string $basis
 * @property string $source
 * @property ?string $module
 * @property ?string $record_id
 * @property string $state
 * @property string $made_by
 * @property ?string $closed_by
 * @property ?\Illuminate\Support\Carbon $closed_at
 * @property ?string $close_reason
 */
class CapitalOption extends Model
{
    use HasUuid;

    protected $table = 'strategic_capital_options';

    protected $guarded = ['id'];

    protected $casts = ['closed_at' => 'datetime'];

    public const OPEN = 'open';

    protected static function booted(): void
    {
        static::updating(function (self $o) {
            if ($o->getOriginal('state') !== self::OPEN || array_diff(array_keys($o->getDirty()), ['state', 'closed_by', 'closed_at', 'close_reason', 'updated_at'])) throw new \LogicException('خيارُ رأس المال لا يُعدَّل بعد كتابته');
        });
        static::deleting(fn () => throw new \LogicException('خيارُ رأس المال لا يُحذف'));
    }
}
