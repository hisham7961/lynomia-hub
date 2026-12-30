<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * شركةٌ في حساب أودو، وربطُها بشركة Hub. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً.
 *
 * @property string $id
 * @property string $connection_id
 * @property int $odoo_id
 * @property string $name
 * @property ?string $currency_code
 * @property ?string $company_id
 * @property ?string $removed_at
 */
class OdooCompany extends Model
{
    use HasUuid;

    protected $table = 'odoo_companies';

    protected $guarded = ['id'];

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Company::class, 'company_id');
    }
}
