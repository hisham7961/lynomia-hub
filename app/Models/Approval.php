<?php

namespace App\Models;

use App\Support\Platform\Api;
use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\Approvals\ApprovalEvents;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الموافقات
 *
 * @property ?string $payload_digest بصمةُ المحتوى كما قُدّم — فارغةٌ في ما سبق الهجرة، فيُعامَل كما كان
 * @property ?string $decided_digest
 * @property ?\Illuminate\Support\Carbon $expires_at
 * @property ?\Illuminate\Support\Carbon $closed_at أُغلق بلا قرار
 * @property ?string $closed_by
 * @property ?string $closed_as
 * @property ?string $closed_note
 * @property ?string $superseded_by
 * @property ?string $turn_id صاحبُ الدور في سلسلةٍ متتابعة (`ApprovalChain`) — فارغٌ حيث يحسم أيُّ عضوٍ وحدَه
 */
class Approval extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Auditable, Searchable, HasVersions;

    /** ما يكتبه صاحبُ الطلب — وحدَه يُستعاد من نسخةٍ قديمة. أعمدةُ الحسم والتنفيذ لا تُستعاد من لقطة */
    public const RESTORABLE = ['title', 'type', 'amount', 'currency', 'reason', 'att_id', 'chain', 'due', 'project_id', 'app_id', 'approver_id', 'details'];

    /** ما كانت عليه حالتُه حين تغيّر محتواه في هذه الحفظة — يصل بين `updating` و`updated` */
    public ?string $contentWas = null;

    /** @var array{turn:?string,by:list<string>,content:bool}|null ما كانت عليه السلسلةُ حين أعادتها هذه الحفظةُ إلى أوّلها */
    public ?array $chainWas = null;

    /** @var array{id:string,dropped:list<string>}|null ما حلّ هذا الطلبُ محلَّه ساعةَ قُدّم */
    public ?array $replaced = null;

    protected $table = 'approvals';
    public const MODULE = 'approvals';
    public const DISPLAY = 'title';

    protected $guarded = ['id', 'version', 'created_by'];

    /** بصمتا المحتوى للخادم وحدَه (`ApprovalContent`): لا في الواجهات، ولا في التدقيق ولا في النسخ */
    protected $hidden = ['payload_digest', 'decided_digest'];

    protected $casts = [
        'amount' => 'decimal:3',
        'chain' => 'array',
        'due' => 'date',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
        'payload' => 'array',
        'decided_at' => 'datetime',
        'expires_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $a): void { ApprovalLife::stamp($a); ApprovalChain::begin($a); });
        static::created(function (self $a): void {
            ApprovalEvents::log($a, ApprovalEvents::REQUESTED, ApprovalLife::whoever());
            ApprovalChain::call($a, ApprovalLife::whoever());
        });
        static::updating(function (self $a): void { ApprovalLife::watch($a); ApprovalChain::sync($a); });
        static::updated(function (self $a): void { ApprovalLife::watched($a); });
    }

    /**
     * **الحفظُ تحت قفل الصفّ:** من قرأ الطلبَ قبل أن يُحسم أو يُعدَّل لا يكتب فوقه بعد ذلك — وإلا بقي «معتمداً» وفيه
     * ما لم يره من اعتمده. ونسخةُ ما قرأه هي الفيصل، من أيِّ بابٍ كُتب.
     */
    public function save(array $options = []): bool
    {
        $seen = $this->getRawOriginal('version');
        if (! $this->exists || $seen === null || ! $this->isDirty()) return parent::save($options);

        return DB::transaction(function () use ($seen, $options) {
            $now = DB::table($this->table)->where('id', $this->getKey())->lockForUpdate()->value('version');
            if ($now !== null && (int) $now !== (int) $seen) {
                $why = ApprovalWords::of('changed_meanwhile');
                if (request()->is('api/*')) Api::abort(Api::VERSION_CONFLICT, 409, $why, ['current_version' => (int) $now, 'your_version' => (int) $seen]);
                throw ValidationException::withMessages(['_version' => $why]);
            }

            return parent::save($options);
        });
    }

    public function auditRedact(array $data): array
    {
        return array_diff_key($data, array_flip($this->hidden));
    }

    /** أينتظر قراراً؟ — الفيصلُ `decided_at` قبل نصِّ الحالة */
    public function isPending(): bool
    {
        return $this->decided_at === null && in_array($this->status, [null, '', 'معلّق'], true);
    }

    public function scopePending(Builder $q): void
    {
        $q->whereNull('decided_at')->where(fn (Builder $w) => $w->whereNull('status')->orWhereIn('status', ['', 'معلّق']));
    }

    /** لماذا لا تُستعاد نسخُه؟ — استعادةُ لقطةٍ قديمةٍ كانت تعيد طلباً حُسم إلى الانتظار فتُنفَّذ عمليتُه مرّتين */
    public function restoreRefusal(): ?string
    {
        return $this->isPending() ? null : ApprovalWords::of($this->closed_as ? 'closed_versions' : 'decided_versions');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Application::class, 'app_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'approver_id');
    }

    /**
     * **من طلب؟** — يُسأل من هنا وحدَه: العمليةُ المحمية تكتبه في `requested_by`، والطلبُ المكتوبُ من نموذجه صاحبُه من كتبه.
     */
    public function requester(): ?string
    {
        return ((string) ($this->requested_by ?: $this->created_by)) ?: null;
    }

    /** ما طلبه هذا الشخص — السؤالُ نفسُه في الاستعلام */
    public function scopeRequestedBy(Builder $q, string $uid): void
    {
        $q->where(fn (Builder $w) => $w->where('requested_by', $uid)
            ->orWhere(fn (Builder $o) => $o->whereNull('requested_by')->where('created_by', $uid)));
    }
}
