<?php

namespace App\Models;

use App\Support\Access\CompanyGrants;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * **شركةٌ بموعد** لشخص: بدايةٌ ونهايةٌ وسببٌ ومانح، وسحبٌ بسبب. فوق `users.companies` لا بدلها.
 *
 * الصفُّ لا يُحذف: من بدأت له منحةٌ يوماً يبقى مقيَّداً بما له الآن (`CompanyGrants`).
 *
 * @property string $id
 * @property string $user_id
 * @property string $company_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string $reason
 * @property string $granted_by
 * @property ?Carbon $revoked_at
 * @property ?string $revoked_by
 * @property ?string $revoked_reason
 * @property ?Carbon $lifted_at
 */
class UserCompanyGrant extends Model
{
    use HasUuid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'user_company_grants';

    protected $guarded = ['id'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime', 'lifted_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saved(fn () => CompanyGrants::forget());
        static::deleted(fn () => CompanyGrants::forget());
    }

    /** ما يفتح شيئاً الآن أو في يومٍ قادم */
    public function scopeOpen(Builder $q): void
    {
        $q->whereNull('revoked_at')->whereNull('lifted_at')->where('ends_at', '>=', now());
    }

    public function isOpen(): bool
    {
        return $this->revoked_at === null && $this->lifted_at === null && now()->lessThanOrEqualTo($this->ends_at);
    }
}
