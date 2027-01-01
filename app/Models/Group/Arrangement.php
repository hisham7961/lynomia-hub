<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * اتفاقٌ بين شركتين عندنا. لا تُعدَّل شروطُه: يُنهى بيومه ويُكتب ما بعده، وما كُتب خطأً يُسحب. ومستندُه يُضاف متى وُجد
 *
 * @property string $id
 * @property string $provider_id
 * @property string $receiver_id
 * @property string $kind
 * @property string $title
 * @property string $starts_on
 * @property ?string $ends_on
 * @property string $price_kind
 * @property string $price_basis
 * @property ?string $currency
 * @property ?string $amount
 * @property ?string $per
 * @property ?string $document_id
 * @property ?string $note
 * @property string $made_by
 * @property ?string $end_reason
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property ?string $withdraw_reason
 */
class Arrangement extends Model
{
    use HasUuid;

    protected $table = 'intercompany_arrangements';

    protected $guarded = ['id'];

    protected $casts = ['ended_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    /** ما يتبدّل بعد الكتابة */
    private const LATER = ['ends_on', 'ended_by', 'ended_at', 'end_reason', 'withdrawn_by', 'withdrawn_at', 'withdraw_reason', 'document_id', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $a) {
            if ($a->getOriginal('withdrawn_at') !== null || array_diff(array_keys($a->getDirty()), self::LATER) || ($a->isDirty('document_id') && $a->getOriginal('document_id') !== null)) throw new \LogicException('شروطُ الاتفاق لا تُعدَّل: يُنهى ويُكتب غيرُه');
        });
        static::deleting(fn () => throw new \LogicException('الاتفاقُ لا يُحذف'));
    }

    public function from(): string
    {
        return substr((string) $this->starts_on, 0, 10);
    }

    public function to(): ?string
    {
        return $this->ends_on === null ? null : substr((string) $this->ends_on, 0, 10);
    }
}
