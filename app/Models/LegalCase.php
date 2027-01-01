<?php

namespace App\Models;

use App\Support\Law\CaseRules;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalCase.php
 *
 * مخالفةٌ أو نزاعٌ أو مطالبةٌ أو دعوى لشركة. ما لا يصحّ فيها يُردّ هنا، فيسري على النموذج والاستيراد والجوال والموافقة معاً
 */
class LegalCase extends Model
{
    use Auditable, HasUuid, HasVersions, Searchable, SoftDeletes;

    protected $table = 'legal_cases';

    public const MODULE = 'cases';

    public const DISPLAY = 'title';

    /** انتهت، فلا يبقى بعدها عملٌ على أحد (`hub_closed_states`) */
    public const ENDED = ['صدر الحكم', 'انتهت بتسوية', 'مسحوبة', 'سقطت'];

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'filed_on' => 'date', 'next_hearing' => 'date', 'step_by' => 'date', 'decided_on' => 'date', 'claimed' => 'decimal:3',
        'tags' => 'array', 'custom' => 'array', 'meta' => 'array', 'archived' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $c) {
            CaseRules::check($c);
        });
        static::updated(fn (self $c) => $c->wasChanged('company_id') && \App\Support\Law\Advisers\AdviserDesk::left('cases', (string) $c->id, (string) $c->getOriginal('company_id')));
        static::deleting(function (self $c) {
            if (! $c->isForceDeleting()) CaseRules::mayDelete($c);
        });
        static::forceDeleted(function (self $c) {
            LegalCaseCost::where('legal_case_id', $c->id)->delete();
        });
    }

    public function hasEnded(): bool
    {
        return in_array((string) $this->status, self::ENDED, true);
    }

    public function costs()
    {
        return $this->hasMany(LegalCaseCost::class, 'legal_case_id');
    }

    /** ما يعترض عليه هذا الاعتراضُ أو الاستئناف */
    public function about()
    {
        return $this->belongsTo(self::class, 'about_id');
    }
}
