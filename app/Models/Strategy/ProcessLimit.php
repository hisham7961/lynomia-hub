<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;

/**
 * مهلةُ مرحلةٍ اتُّفق عليها. لا تُعدَّل: ما يتغيّر نسخةٌ بعدها تُنهيها
 *
 * @property int $id
 * @property string $company_id
 * @property string $module
 * @property string $stage
 * @property int $version
 * @property int $days
 * @property string $set_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?string $ended_by
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class ProcessLimit extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'days' => 'integer', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('ended_at') !== null || array_diff(array_keys($m->getDirty()), ['ended_at', 'ended_by', 'updated_at'])) throw new \LogicException('المهلةُ لا تُعدَّل، بل تُكتب نسخةٌ بعدها');
        });
        static::deleting(fn () => throw new \LogicException('المهلةُ لا تُحذف، بل تُنهى'));
    }
}
