<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * نسخةٌ من إعداد قوائم مجموعة. لا تُعدَّل: ما يتغيّر نسخةٌ بعدها
 *
 * @property string $id
 * @property string $group_id
 * @property int $version
 * @property string $currency
 * @property string $flow_rate
 * @property string $equity_rate
 * @property string $basis
 * @property array<string, string> $investments
 * @property list<array{key: string, label: string, place: string}> $lines
 * @property array<string, string> $accounts
 * @property string $made_by
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class GroupSetup extends Model
{
    use HasUuid;

    protected $table = 'company_group_setups';

    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'investments' => 'array', 'lines' => 'array', 'accounts' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('إعدادُ القوائم لا يُعدَّل، بل تُكتب نسخةٌ بعده'));
        static::deleting(fn () => throw new \LogicException('إعدادُ القوائم لا يُحذف'));
    }
}
