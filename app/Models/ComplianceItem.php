<?php

namespace App\Models;

use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class ComplianceItem extends Model
{
    use HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'compliance_items';
    public const MODULE = 'compliance';
    public const DISPLAY = 'title';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'due' => 'date', 'renewed_at' => 'date',
        'tags' => 'array', 'custom' => 'array', 'meta' => 'array',
        'archived' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (self $i) => FilingDesk::mayDeleteRecord($i));
    }

    /** القفلُ قبل السؤال: تقديمٌ يُعتمد في اللحظة نفسِها يُقرأ قبل الحذف أو بعده */
    public function delete(): ?bool
    {
        return DB::transaction(function () {
            static::withTrashed()->whereKey($this->getKey())->lockForUpdate()->value('id');

            return parent::delete();
        });
    }
}
