<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * قيدُ مجموعة: لا يدخل دفترَ شركة. لا يُعدَّل، بل يُسحب بسببه ويُكتب غيرُه
 *
 * @property string $id
 * @property string $group_id
 * @property string $kind
 * @property string $title
 * @property string $from_day
 * @property ?string $to_day
 * @property string $currency
 * @property list<array{line: string, company: ?string, debit: string, credit: string}> $lines
 * @property ?string $subject_id
 * @property ?string $note
 * @property ?string $document_id
 * @property string $made_by
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property ?string $withdraw_reason
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class GroupEntry extends Model
{
    use HasUuid;

    protected $table = 'company_group_entries';

    protected $guarded = ['id'];

    protected $casts = ['lines' => 'array', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $e) {
            if ($e->getOriginal('withdrawn_at') !== null || array_diff(array_keys($e->getDirty()), ['withdrawn_by', 'withdrawn_at', 'withdraw_reason', 'updated_at'])) throw new \LogicException('قيدُ المجموعة لا يُعدَّل، بل يُسحب');
        });
        static::deleting(fn () => throw new \LogicException('قيدُ المجموعة لا يُحذف'));
    }

    public function from(): string
    {
        return substr((string) $this->from_day, 0, 10);
    }

    public function to(): ?string
    {
        return $this->to_day === null ? null : substr((string) $this->to_day, 0, 10);
    }
}
