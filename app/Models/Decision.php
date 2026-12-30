<?php

namespace App\Models;

use App\Support\Insights\Decisions\DecisionCase;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

/** سجل القرارات */
class Decision extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'decisions';
    public const MODULE = 'decisions';
    public const DISPLAY = 'title';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'due' => 'date',
        'date' => 'date',
        'parts' => 'array',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
    ];

    /** القرارُ النافذ لا يُعدَّل نصُّه بل تُفتح له جولةٌ جديدة. والموعدُ والمسؤولُ والحالةُ متابعةٌ فتبقى مفتوحة */
    protected static function booted(): void
    {
        static::updating(function (self $m) {
            foreach (['title', 'reason'] as $col) {
                if (trim((string) $m->$col) !== trim((string) $m->getOriginal($col)) && DecisionCase::inForce((string) $m->id)) {
                    throw ValidationException::withMessages([$col => 'هذا القرار نافذ، فلا يُعدَّل نصُّه ولا سببه. أعد فتحه من صفحته أولاً.']);
                }
            }
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Client::class, 'client_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'owner_id');
    }

    public function exec(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'exec_id');
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Meeting::class, 'meeting_id');
    }
}
