<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * قولُ إنسان: جهةُ الاتصال هذه في أودو هي هذه الشركةُ عندنا، أو ليست هي
 *
 * @property string $id
 * @property string $connection_id
 * @property int $partner_odoo_id
 * @property string $company_id
 * @property bool $is_it
 * @property ?string $note
 * @property string $said_by
 * @property ?string $live_key
 * @property ?string $ended_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 */
class IntercompanyContact extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['partner_odoo_id' => 'integer', 'is_it' => 'boolean', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $c): void {
            $c->live_key = $c->ended_at === null ? "{$c->connection_id}:{$c->partner_odoo_id}:{$c->company_id}" : null;
        });
        static::updating(function (self $c) {
            if (array_diff(array_keys($c->getDirty()), ['ended_by', 'ended_at', 'live_key', 'updated_at'])) throw new \LogicException('القولُ في جهةِ اتصالٍ لا يُعدَّل، بل يُنهى ويُقال غيرُه');
        });
        static::deleting(fn () => throw new \LogicException('القولُ في جهةِ اتصالٍ لا يُحذف'));
    }
}
