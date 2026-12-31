<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * نسخةٌ من ورقة دخول سوق. لا تُعدَّل: ما يتغيّر نسخةٌ بعدها. والقرارُ يُكتب عليها مرةً واحدة
 *
 * @property string $id
 * @property string $market_id
 * @property string $company_id
 * @property int $version
 * @property string $offer
 * @property list<array{key: string, state: string, note: ?string}> $asks
 * @property ?string $stops
 * @property ?string $note
 * @property list<array{q: string, state: string, ids: list<int>}> $stood
 * @property string $print
 * @property string $written_by
 * @property ?string $verdict
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $decision_id
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class MarketPaper extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'asks' => 'array', 'stood' => 'array', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('verdict') !== null || array_diff(array_keys($m->getDirty()), ['verdict', 'decided_by', 'decided_at', 'decision_id', 'updated_at'])) {
                throw new \LogicException('نسخةُ الورقة لا تُعدَّل، بل تُكتب نسخةٌ بعدها');
            }
        });
        static::deleting(fn () => throw new \LogicException('نسخةُ الورقة لا تُحذف'));
    }
}
