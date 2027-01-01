<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** الشركات */
class Company extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'companies';
    public const MODULE = 'companies';
    public const DISPLAY = 'name_ar';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'founded' => 'date',
        'tags' => 'array',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
    ];

    protected static function booted(): void
    {
        // قائمة الشركات في الشريط العلوي مخبأة ٥ دقائق — بلا هذا الإبطال تبقى
        // شركة جديدة أو مُعادُ تسميتها غائبةً عن المبدّل حتى انتهاء الكاش
        $bust = function (): void {
            \Illuminate\Support\Facades\Cache::forget('topbar:companies');
            \App\Support\Platform\CompanyFeatures::forget();
        };
        static::saved($bust);
        static::deleted($bust);
        static::restored($bust);
    }
}
