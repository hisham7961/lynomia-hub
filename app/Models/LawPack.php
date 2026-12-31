<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * قواعدُ دولةٍ واحدة. لا يُقرأ منها حكمٌ حتى يُعتمد بيانُ ما تغطّيه (`RuleKinds::COVERAGE`)
 *
 * @property string $id
 * @property string $country
 * @property ?string $created_by
 */
class LawPack extends Model
{
    use HasUuid;

    protected $table = 'law_packs';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('قواعدُ الدولة لا تُحذف'));
    }

    /** @return HasMany<LawRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(LawRule::class, 'pack_id');
    }

    /** @return HasMany<LawSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(LawSource::class, 'pack_id');
    }
}
