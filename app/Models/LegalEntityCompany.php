<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * شركةٌ من شركات Hub وكيانُها القانونيّ: اقتراحٌ، ثم تحقُّق، ثم إنهاء. وما انتهى يبقى بسببه
 *
 * @property string $id
 * @property string $legal_entity_id
 * @property string $company_id
 * @property string $state
 * @property ?string $live_key
 * @property ?string $basis
 * @property ?string $created_by
 * @property ?string $verified_by
 * @property ?\Illuminate\Support\Carbon $verified_at
 * @property ?string $ended_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?string $end_reason
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property ?array<string, ?string> $company_said هويّةُ الشركة يومَ اقتُرح الربط
 * @property-read ?Company $company
 * @property-read ?LegalEntity $entity
 */
class LegalEntityCompany extends Model
{
    use HasUuid;

    public const STATES = ['proposed' => 'ينتظر التحقق', 'verified' => 'متحقَّق منه', 'refused' => 'رُدَّ', 'ended' => 'انتهى'];

    protected $table = 'legal_entity_companies';

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'proposed'];

    protected $casts = ['verified_at' => 'datetime', 'ended_at' => 'datetime', 'company_said' => 'array'];

    protected static function booted(): void
    {
        // المفتاحُ الحيّ من الحال وحدَها، فلا يُنسى عند الإنهاء
        static::saving(function (self $l): void {
            $l->live_key = in_array($l->state, ['proposed', 'verified'], true) ? $l->company_id : null;
        });
        static::updated(fn (self $l) => $l->wasChanged('state') && $l->getOriginal('state') === 'verified' && \App\Support\Law\Advisers\AdviserDesk::left('entity', (string) $l->legal_entity_id, (string) $l->company_id));
        static::deleting(fn () => throw new \LogicException('الربطُ لا يُحذف، بل يُنهى بسببه'));
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /** @return BelongsTo<LegalEntity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }
}
