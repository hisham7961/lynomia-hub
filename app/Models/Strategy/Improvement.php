<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * تحسينٌ على فكرةٍ أو تغييرٍ أو مهمة. ما يُقاس به وخطُّ أساسه يُكتبان مرةً واحدة قبل التنفيذ ولا يُعدَّلان
 *
 * @property string $id
 * @property string $company_id
 * @property string $name
 * @property 'ideas'|'changes'|'tasks' $module
 * @property string $record_id
 * @property string $gauge
 * @property string $gauge_name
 * @property string $gauge_print
 * @property ?string $unit
 * @property 'up'|'down' $better
 * @property int $days
 * @property numeric-string $base
 * @property ?\Illuminate\Support\Carbon $base_from
 * @property \Illuminate\Support\Carbon $base_to
 * @property string $created_by
 * @property 'open'|'dropped' $state
 * @property ?string $dropped_why
 * @property ?string $dropped_by
 * @property ?\Illuminate\Support\Carbon $dropped_on
 * @property ?string $lesson
 * @property ?string $lesson_by
 * @property ?\Illuminate\Support\Carbon $lesson_on
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class Improvement extends Model
{
    use HasUuid;

    private const MOVES = ['state', 'dropped_why', 'dropped_by', 'dropped_on', 'lesson', 'lesson_by', 'lesson_on', 'updated_at'];

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'open'];

    protected $casts = ['days' => 'integer', 'base' => 'decimal:6', 'base_from' => 'date', 'base_to' => 'date', 'dropped_on' => 'date', 'lesson_on' => 'date'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if (array_diff(array_keys($m->getDirty()), self::MOVES)) throw new \LogicException('خطُّ الأساس وما يُقاس به لا يُعدَّلان بعد كتابتهما');
        });
        static::deleting(fn () => throw new \LogicException('التحسينُ لا يُحذف، بل يُترك بسببه'));
    }
}
