<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * **سطرٌ في سيرة طلب** — كلُّ خطوةٍ ومحاولةٍ رُفضت. يُكتب ولا يُعدَّل ولا يُحذف.
 *
 * والترتيبُ من `id` المتزايد: قرارٌ وتنفيذُه يقعان في ثانيةٍ واحدة فلا يفصل بينهما `created_at`.
 *
 * @property int $id
 * @property string $approval_id
 * @property string $action
 * @property ?string $actor_id
 * @property ?string $from_status
 * @property ?string $to_status
 * @property ?string $digest
 * @property ?string $seen_digest
 * @property ?int $step
 * @property ?string $reason
 * @property ?string $note
 * @property ?string $surface
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class ApprovalEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'approval_events';

    protected $guarded = ['id'];

    protected $casts = ['step' => 'integer', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }
}
