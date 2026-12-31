<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;

/**
 * ما قيل عن قيمة تحسين: متوقَّعٌ أو مقيسٌ أو مصدَّق. لا يُعدَّل: ما يتغيّر نسخةٌ بعدها تُنهيه. و`moved_*` ما يقوله
 * المصدرُ اليوم إن خالف ما كُتب
 *
 * @property int $id
 * @property string $improvement_id
 * @property string $company_id
 * @property 'expected'|'measured'|'attested' $kind
 * @property int $version
 * @property numeric-string $amount
 * @property ?numeric-string $cost
 * @property ?string $cost_currency
 * @property ?array<string, mixed> $ground
 * @property ?string $beside
 * @property ?string $note
 * @property ?string $written_by
 * @property ?numeric-string $moved_to
 * @property ?\Illuminate\Support\Carbon $moved_at
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class ImprovementValue extends Model
{
    private const MOVES = ['moved_to', 'moved_at', 'ended_at', 'updated_at'];

    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'amount' => 'decimal:6', 'cost' => 'decimal:3', 'ground' => 'array', 'moved_to' => 'decimal:6', 'moved_at' => 'datetime', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('ended_at') !== null || array_diff(array_keys($m->getDirty()), self::MOVES)) throw new \LogicException('قيمةُ التحسين لا تُعدَّل، بل تُكتب نسخةٌ بعدها');
        });
        static::deleting(fn () => throw new \LogicException('قيمةُ التحسين لا تُحذف'));
    }
}
