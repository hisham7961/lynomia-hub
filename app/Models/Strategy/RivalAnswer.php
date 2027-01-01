<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * ردٌّ على سعر منافس. ما اختير وما كان متوقَّعاً يومَه لا يُعدَّلان
 *
 * @property string $id
 * @property string $company_id
 * @property string $item_id
 * @property string $answer
 * @property string $why
 * @property \Illuminate\Support\Carbon $look_on
 * @property 'chosen'|'done'|'looked'|'dropped' $state
 * @property array<string, mixed> $stood
 * @property string $chosen_by
 * @property ?\Illuminate\Support\Carbon $done_on
 * @property ?string $done_by
 * @property ?string $outcome
 * @property ?string $closed_by
 * @property ?\Illuminate\Support\Carbon $closed_at
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class RivalAnswer extends Model
{
    use HasUuid;

    public const OPEN = ['chosen', 'done'];

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'chosen'];

    protected $casts = ['look_on' => 'date', 'done_on' => 'date', 'closed_at' => 'datetime', 'stood' => 'array'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if (! in_array($m->getOriginal('state'), self::OPEN, true) || array_diff(array_keys($m->getDirty()), ['state', 'done_on', 'done_by', 'outcome', 'closed_by', 'closed_at', 'updated_at'])) throw new \LogicException('ما اختير ردّاً على منافسٍ لا يُعدَّل بعد كتابته');
        });
        static::deleting(fn () => throw new \LogicException('ردٌّ على منافسٍ لا يُحذف'));
    }
}
