<?php

namespace App\Models\Strategy;

use App\Models\Company;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * خطةٌ استراتيجية لشركةٍ وفترة. ما فيها في نسخها، والنافذةُ منها واحدة
 *
 * @property string $id
 * @property string $company_id
 * @property string $name
 * @property string $state
 * @property ?string $ended_why
 * @property ?string $created_by
 */
class Plan extends Model
{
    use HasUuid;

    protected $table = 'strategic_plans';

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'draft'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('الخطةُ لا تُحذف، بل تُنهى'));
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /** @return HasMany<PlanVersion, $this> */
    public function versions(): HasMany
    {
        $many = $this->hasMany(PlanVersion::class, 'plan_id');
        $many->orderBy('version');

        return $many;
    }

    /** @return HasMany<PlanReview, $this> */
    public function reviews(): HasMany
    {
        $many = $this->hasMany(PlanReview::class, 'plan_id');
        $many->orderByDesc('on_day');

        return $many;
    }
}
