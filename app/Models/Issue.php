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

/** المشاكل والمخاطر */
class Issue extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'issues';
    public const MODULE = 'issues';
    public const DISPLAY = 'title';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'found' => 'date',
        // موعدُ المعالجة (v2.558) — نظيرُ `found` و`closed` فيُعامَل معاملتَهما
        'due' => 'date',
        'closed' => 'date',
        'review_on' => 'date', 'exposure' => 'decimal:3',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
    ];

    /** لا يُغلق خطرٌ بلا دليلٍ من أيّ بابٍ كُتب، ولو حُفظ بلا أحداث (`saveQuietly` في مسارات العمل) */
    public function save(array $options = []): bool
    {
        \App\Support\Insights\Duties\RiskClosure::guard($this);

        return parent::save($options);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Application::class, 'app_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Website::class, 'site_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Ticket::class, 'ticket_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'assignee_id');
    }
}
