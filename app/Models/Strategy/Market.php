<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * سوقٌ تنظر شركةٌ في دخوله. ما يُعرف عنه في `market_facts`، وورقةُ دخوله في `market_papers`
 *
 * @property string $id
 * @property string $company_id
 * @property string $name
 * @property ?string $country
 * @property ?string $about
 * @property 'people'|'firms'|'both' $buyers
 * @property 'open'|'aside' $state
 * @property ?string $state_why
 * @property ?string $state_by
 * @property ?\Illuminate\Support\Carbon $state_on
 * @property string $same_key
 * @property ?string $created_by
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class Market extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'open', 'buyers' => 'both'];

    protected $casts = ['state_on' => 'date'];

    protected static function booted(): void
    {
        static::saving(function (self $m) {
            $m->same_key = sha1(implode('|', [$m->company_id, hub_ar_norm((string) $m->name), hub_ar_norm((string) $m->country)]));
        });
        static::deleting(fn () => throw new \LogicException('السوقُ لا يُحذف، بل يُترك بسببه'));
    }
}
