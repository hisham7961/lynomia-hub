<?php

namespace App\Models;

use App\Support\Metrics\Planning\BudgetPlan;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** الميزانيات */
class Budget extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'budgets';
    public const MODULE = 'budgets';
    public const DISPLAY = 'name';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'date_from' => 'date',
        'date_to' => 'date',
        'amount' => 'decimal:3',
        'alert_pct' => 'decimal:3',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
    ];

    /**
     * موازنةُ الأساس (`basis`) مبلغُها من نسختها المعتمدة، فلا يُكتب من النموذج العامّ ولا من الاستيراد ولا من استعادة نسخة:
     * ذلك اعتمادٌ بلا معتمِد. وسائرُ الموازنات كما كانت.
     */
    protected static function booted(): void
    {
        static::saving(fn (self $b) => BudgetPlan::guard($b));
        static::deleting(function (self $b) {
            if ($b->basis_key !== null) $b->forceFill(['basis_key' => null])->saveQuietly();
        });
        static::restoring(fn (self $b) => BudgetPlan::reclaim($b));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Company::class, 'company_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function cc(): BelongsTo
    {
        return $this->belongsTo(\App\Models\CostCenter::class, 'cc_id');
    }
}
