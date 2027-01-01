<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * **مكتبُ موظفين رقميين في شركةٍ واحدة، وله مسؤولٌ بشريّ.** يكتبه `App\Support\Ai\Workforce\Offices` وحدَه.
 *
 * @property string $id
 * @property string $name
 * @property ?string $about
 * @property string $company_id
 * @property string $responsible_user_id
 * @property string $state
 * @property ?bool $needs_review لا تُقبل مسوداتُه بلا مراجعةٍ مستقلة
 * @property-read ?User $responsible
 * @property-read ?Company $company
 */
class AiOffice extends Model
{
    use HasUuid;

    protected $table = 'ai_offices';

    protected $guarded = ['id'];

    protected $casts = ['closed_at' => 'datetime', 'needs_review' => 'boolean'];

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
