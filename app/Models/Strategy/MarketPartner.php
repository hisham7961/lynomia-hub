<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * جهةٌ قد نعمل معها في سوق. اسمُ جهةٍ لا اسمُ شخص
 *
 * @property string $id
 * @property string $company_id
 * @property string $market_id
 * @property string $name
 * @property string $role
 * @property string $source
 * @property ?string $url
 * @property \Illuminate\Support\Carbon $seen_on
 * @property ?string $note
 * @property list<array{key: string, state: string, paper: ?string, until: ?string}> $checks
 * @property 'found'|'agreed'|'dropped' $state
 * @property ?string $why
 * @property int $version
 * @property string $made_by
 * @property ?string $changed_by
 * @property ?\Illuminate\Support\Carbon $updated_at
 */
class MarketPartner extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'found', 'version' => 1];

    protected $casts = ['seen_on' => 'date', 'checks' => 'array', 'version' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('شريكٌ محتملٌ لا يُحذف، بل يُترك بسببه'));
    }
}
