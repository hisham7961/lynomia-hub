<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * تغيُّرٌ رُئي في صفحةٍ يومَه: أسطرٌ قليلة مما جدّ، وعددُ ما ذهب. لا يُكتب بعدها إلا من قرأه
 *
 * @property int $id
 * @property string $page_id
 * @property string $company_id
 * @property 'text'|'gone'|'back' $kind
 * @property \Illuminate\Support\Carbon $seen_at
 * @property ?\Illuminate\Support\Carbon $since
 * @property ?list<string> $added
 * @property int $added_count
 * @property ?list<string> $was
 * @property int $gone_count
 * @property ?string $done_by
 * @property ?\Illuminate\Support\Carbon $done_at
 */
class WatchedPageChange extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['added_count' => 0, 'gone_count' => 0];

    protected $casts = ['seen_at' => 'datetime', 'since' => 'datetime', 'done_at' => 'datetime', 'added' => 'array', 'was' => 'array', 'added_count' => 'integer', 'gone_count' => 'integer'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('done_at') !== null || array_diff(array_keys($m->getDirty()), ['done_by', 'done_at', 'updated_at'])) throw new \LogicException('ما رُئي في الصفحة يبقى كما رُئي');
        });
        static::deleting(fn () => throw new \LogicException('ما رُئي في الصفحة لا يُحذف'));
    }

    /** @return BelongsTo<WatchedPage, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(WatchedPage::class, 'page_id');
    }
}
