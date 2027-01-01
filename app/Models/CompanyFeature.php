<?php

namespace App\Models;

use App\Support\Platform\CompanyFeatures;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** قرارُ تفعيل قدرةٍ لشركةٍ بعينها — القراءةُ عبر `App\Support\Platform\CompanyFeatures`. */
class CompanyFeature extends Model
{
    use HasUuid;

    protected $table = 'company_features';

    protected $guarded = ['id'];

    protected $casts = ['enabled' => 'boolean', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saved(CompanyFeatures::forget(...));
        static::deleted(CompanyFeatures::forget(...));
    }
}
