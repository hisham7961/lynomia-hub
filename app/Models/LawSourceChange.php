<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * ما تغيّر في صفحة نصٍّ رسمي. يُكتب مرّةً ولا يُعدَّل منه إلا أنه نُظر فيه
 *
 * @property string $id
 * @property string $source_id
 * @property string $pack_id
 * @property string $kind
 * @property ?Carbon $since
 * @property Carbon $seen_at
 * @property ?array<int, array{0: int, 1: string}> $added
 * @property ?array<int, array{0: int, 1: string}> $removed
 * @property int $added_count
 * @property int $removed_count
 * @property ?array<int, string> $rules
 * @property ?Carbon $done_at
 * @property ?string $done_by
 * @property ?string $done_note
 */
class LawSourceChange extends Model
{
    use HasUuid;

    public const KINDS = ['text' => 'تغيّر نصُّها', 'gone' => 'لم تعد موجودة', 'back' => 'عادت بعد أن اختفت'];

    protected $table = 'law_source_changes';

    protected $guarded = ['id'];

    protected $casts = ['since' => 'datetime', 'seen_at' => 'datetime', 'done_at' => 'datetime', 'added' => 'array', 'removed' => 'array', 'rules' => 'array', 'added_count' => 'integer', 'removed_count' => 'integer'];

    protected static function booted(): void
    {
        static::updating(function (self $c): void {
            $only = array_diff(array_keys($c->getDirty()), ['done_at', 'done_by', 'done_note', 'updated_at']) === [];
            throw_if($c->getOriginal('done_at') !== null || ! $only, \LogicException::class, 'ما تغيّر في النصّ يبقى كما رُصد');
        });
        static::deleting(fn () => throw new \LogicException('ما رُصد من تغيُّرٍ لا يُحذف'));
    }
}
