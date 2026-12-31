<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * ضريبةٌ على كيانٍ كما سمّاها إنسان. لا نسبةَ فيها ولا قاعدة
 *
 * @property string $id
 * @property string $legal_entity_id
 * @property string $name
 * @property ?string $authority
 * @property string $currency
 * @property list<string> $accounts
 * @property string $made_by
 * @property ?\Illuminate\Support\Carbon $closed_at
 */
class EntityTax extends Model
{
    use HasUuid;

    protected $table = 'entity_taxes';

    protected $guarded = ['id'];

    protected $casts = ['accounts' => 'array', 'closed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('ضريبةُ الكيان لا تُحذف، بل تُغلق'));
    }
}
