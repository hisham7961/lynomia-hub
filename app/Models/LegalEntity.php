<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * الشخصُ القانونيّ خلف شركةٍ أو أكثر. لا يُقرأ إلا من `App\Support\Law\EntityScope`
 *
 * @property string $id
 * @property string $kind
 * @property string $status
 * @property ?string $name_ar
 * @property ?string $name_en
 * @property string $country
 * @property ?string $place
 * @property ?string $form
 * @property ?string $registration_no
 * @property ?string $tax_no
 * @property ?string $currency
 * @property ?\Illuminate\Support\Carbon $formed_on
 * @property ?\Illuminate\Support\Carbon $dissolved_on
 * @property ?string $notes
 * @property ?array<string, mixed> $meta
 * @property ?string $created_by
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class LegalEntity extends Model
{
    use HasUuid;

    public const KINDS = ['registered' => 'مسجَّل', 'planned' => 'مخطَّط له'];

    public const STATUSES = ['draft' => 'مسودة', 'active' => 'قائم', 'dormant' => 'خامل', 'suspended' => 'موقوف', 'liquidating' => 'تحت التصفية', 'dissolved' => 'منحلّ'];

    protected $table = 'legal_entities';

    protected $guarded = ['id'];

    protected $attributes = ['kind' => 'registered', 'status' => 'draft'];

    protected $casts = ['formed_on' => 'date', 'dissolved_on' => 'date', 'meta' => 'array'];

    protected static function booted(): void
    {
        static::deleting(function (self $e): void {
            throw_unless($e->isDisposable(), \LogicException::class, 'الكيانُ لا يُحذف، بل يُحلّ. والمسودةُ التي لم تُربط وحدَها تُحذف');
        });
    }

    public function name(): string
    {
        return (string) ($this->name_ar ?: $this->name_en);
    }

    /** مسودةٌ لم تُربط بشركةٍ قطّ، أو رُدَّ اقتراحُ ربطها */
    public function isDisposable(): bool
    {
        return $this->status === 'draft' && ! $this->links()->where('state', '!=', 'refused')->exists();
    }

    /** @return HasMany<LegalEntityCompany, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(LegalEntityCompany::class, 'legal_entity_id');
    }

    /** الربطُ المتحقَّقُ وحدَه يفتح */
    public function verified()
    {
        return $this->links()->where('state', 'verified');
    }

    /** @return HasMany<LegalEntityGrant, $this> */
    public function grants(): HasMany
    {
        return $this->hasMany(LegalEntityGrant::class, 'legal_entity_id');
    }

    /** @return HasMany<LegalEntityFact, $this> */
    public function facts(): HasMany
    {
        return $this->hasMany(LegalEntityFact::class, 'legal_entity_id');
    }
}
