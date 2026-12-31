<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * قاعدةٌ في دولة: رقمُها ونوعُها، وكلُّ ما تقوله في نسخها
 *
 * @property string $id
 * @property string $pack_id
 * @property int $no
 * @property string $kind
 * @property ?string $created_by
 * @property-read ?LawPack $pack
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LawRuleVersion> $versions
 */
class LawRule extends Model
{
    use HasUuid;

    protected $table = 'law_rules';

    protected $guarded = ['id'];

    protected $casts = ['no' => 'integer'];

    /** مرجعُها الثابت، مثل `KW-3` */
    public function ref(): string
    {
        return $this->pack?->country . '-' . $this->no;
    }

    /** @return BelongsTo<LawPack, $this> */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(LawPack::class, 'pack_id');
    }

    /** @return HasMany<LawRuleVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(LawRuleVersion::class, 'rule_id');
    }
}
