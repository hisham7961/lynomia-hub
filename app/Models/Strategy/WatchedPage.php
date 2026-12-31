<?php

namespace App\Models\Strategy;

use App\Models\Competitor;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * صفحةٌ عامة كتبها إنسانٌ لنراقبها. يُحفظ منها بصماتُ سطورها لا نصُّها، إلا إن طُلب الاستخراجُ منها (`facts`)
 *
 * @property string $id
 * @property string $company_id
 * @property ?string $competitor_id
 * @property string $name
 * @property string $url
 * @property string $url_key
 * @property ?string $words
 * @property 'day'|'week' $every
 * @property 'on'|'off' $state
 * @property string $created_by
 * @property ?string $last
 * @property ?\Illuminate\Support\Carbon $tried_at
 * @property ?\Illuminate\Support\Carbon $read_at
 * @property ?\Illuminate\Support\Carbon $next_at
 * @property int $misses
 * @property int $in_a_row
 * @property ?string $title
 * @property ?string $landed
 * @property ?string $prints
 * @property ?list<string> $kept
 * @property ?\Illuminate\Support\Carbon $looks_on
 * @property int $looks
 * @property ?\Illuminate\Support\Carbon $busy_until
 * @property ?bool $facts
 * @property ?int $within
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, WatchedPageChange> $news
 */
class WatchedPage extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $attributes = ['every' => 'day', 'state' => 'on', 'misses' => 0, 'in_a_row' => 0, 'looks' => 0];

    protected $casts = ['tried_at' => 'datetime', 'read_at' => 'datetime', 'next_at' => 'datetime', 'busy_until' => 'datetime', 'looks_on' => 'date', 'kept' => 'array', 'misses' => 'integer', 'in_a_row' => 'integer', 'looks' => 'integer', 'facts' => 'boolean', 'within' => 'integer'];

    /** @return BelongsTo<Competitor, $this> */
    public function competitor(): BelongsTo
    {
        return $this->belongsTo(Competitor::class, 'competitor_id');
    }

    /** الأحدثُ أولاً @return HasMany<WatchedPageChange, $this> */
    public function news(): HasMany
    {
        $many = $this->hasMany(WatchedPageChange::class, 'page_id');
        $many->orderByDesc('id');

        return $many;
    }
}
