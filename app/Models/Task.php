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

/** المهام */
class Task extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, HasVersions, Searchable;

    protected $table = 'tasks';
    public const MODULE = 'tasks';
    public const DISPLAY = 'title';

    protected $guarded = ['id', 'version', 'created_by', 'assignee_deployment_id'];

    /** للمهمّة مسؤولٌ واحد: إنسانٌ أو موظفٌ رقميّ. ومن أيِّ بابٍ كُتبت */
    protected static function booted(): void
    {
        static::saving(function (self $t): void {
            if (filled($t->getAttribute('assignee_id')) && filled($t->getAttribute('assignee_deployment_id'))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['assigneeId' => 'هذه المهمة بيد موظف رقمي. اسحبها منه أولاً ثم أسندها إلى زميل']);
            }
        });

        // عملُ موظفٍ رقميٍّ عليها ينتهي بانتهائها من أيِّ بابٍ كُتبت، ويعود ما أنهاه حذفُها إن استُعيدت
        $his = fn (self $t): bool => filled($t->getAttribute('assignee_deployment_id'));
        static::updated(function (self $t) use ($his): void {
            if ($his($t) && $t->wasChanged('status') && hub_is_closed($t->status)) \App\Support\Ai\Workforce\Orders::taskEnded((string) $t->id, \App\Support\Ai\Workforce\Orders::WHY_CLOSED);
        });
        static::deleted(function (self $t) use ($his): void {
            if ($his($t)) \App\Support\Ai\Workforce\Orders::taskEnded((string) $t->id, \App\Support\Ai\Workforce\Orders::WHY_DELETED);
        });
        static::restored(function (self $t) use ($his): void {
            if ($his($t)) \App\Support\Ai\Workforce\Orders::taskBack($t);
        });
    }

    protected $casts = [
        'parts' => 'array',
        'start_date' => 'date',
        'due' => 'date',
        'est_h' => 'decimal:3',
        'act_h' => 'decimal:3',
        'progress' => 'decimal:3',
        'tags' => 'array',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
        'private' => 'boolean',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'assignee_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Ticket::class, 'ticket_id');
    }
}
