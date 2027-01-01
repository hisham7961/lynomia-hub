<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * **موظفٌ رقميّ في شركة** — ليس صفّاً في `users` ولا `employees`، ولا يدخل به أحد.
 * يكتبه `App\Support\Ai\Workforce\Staff` وحدَه، وما يجوز له يحكمه `Judge` عند كلِّ خطوة.
 *
 * @property string $id
 * @property string $name
 * @property string $role_key
 * @property string $company_id
 * @property ?string $office_id
 * @property string $state
 * @property ?string $version_id
 * @property ?string $responsible_user_id
 * @property ?string $created_by
 * @property-read ?AiDeploymentVersion $version
 * @property-read ?User $responsible
 * @property-read ?Company $company
 * @property-read ?AiOffice $office
 */
class AiDeployment extends Model
{
    use HasUuid;

    protected $table = 'ai_deployments';

    protected $guarded = ['id'];

    public function version(): BelongsTo
    {
        return $this->belongsTo(AiDeploymentVersion::class, 'version_id');
    }

    /** الأحدثُ أوّلاً @return HasMany<AiDeploymentVersion, $this> */
    public function versions(): HasMany
    {
        $of = $this->hasMany(AiDeploymentVersion::class, 'deployment_id');
        $of->orderByDesc('number');

        return $of;
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(AiOffice::class, 'office_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
