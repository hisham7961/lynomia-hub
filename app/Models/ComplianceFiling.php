<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalFiling.php
 *
 * تقديمٌ واحدٌ لجهةٍ عن فترة، على سجلِّ امتثال. يكتبه `FilingDesk` وحدَه
 *
 * @property string $id
 * @property string $item_id
 * @property string $company_id
 * @property string $legal_entity_id
 * @property \Illuminate\Support\Carbon $period_from
 * @property \Illuminate\Support\Carbon $period_to
 * @property int $no
 * @property ?string $amends_id
 * @property ?string $open_key
 * @property string $state
 * @property string $basis
 * @property ?string $rule_version_id
 * @property ?string $said_by
 * @property ?string $said_where
 * @property ?string $summary
 * @property bool $said_private
 * @property ?string $title_was
 * @property ?string $authority_was
 * @property ?string $paper_id
 * @property ?string $paper_print
 * @property ?list<string> $hands
 * @property ?string $created_by
 * @property ?string $prepared_by
 * @property ?\Illuminate\Support\Carbon $prepared_at
 * @property ?string $decided_by
 * @property ?\Illuminate\Support\Carbon $decided_at
 * @property ?string $digest
 * @property ?string $returned_why
 * @property ?\Illuminate\Support\Carbon $filed_on
 * @property ?string $filed_by
 * @property ?string $reference
 * @property ?string $receipt_id
 * @property ?string $shared_why
 * @property ?\Illuminate\Support\Carbon $due_was
 * @property ?string $result
 * @property ?\Illuminate\Support\Carbon $result_on
 * @property ?string $result_note
 * @property ?string $end_reason
 * @property-read ?ComplianceItem $item
 */
class ComplianceFiling extends Model
{
    use HasUuid;

    public const STATES = ['draft' => 'يُعدّ', 'waiting' => 'ينتظر القرار', 'approved' => 'اعتُمد، ولم يُسجَّل تقديمُه', 'filed' => 'قُدّم', 'dropped' => 'تُرك'];

    public const RESULTS = ['accepted' => 'قبلته الجهة', 'rejected' => 'ردّته الجهة'];

    protected $table = 'compliance_filings';

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'draft', 'no' => 1, 'said_private' => false];

    protected $casts = ['no' => 'integer', 'said_private' => 'boolean', 'hands' => 'array', 'period_from' => 'date', 'period_to' => 'date', 'prepared_at' => 'datetime', 'decided_at' => 'datetime', 'filed_on' => 'date', 'recorded_at' => 'datetime', 'due_was' => 'date', 'result_on' => 'date', 'ended_at' => 'datetime'];

    public function isOpen(): bool
    {
        return in_array($this->state, ['draft', 'waiting', 'approved'], true);
    }

    /** يومُ السؤال عن القاعدة: آخرُ الفترة، أو اليومُ إن لم تنتهِ */
    public function day(): string
    {
        return min($this->period_to->toDateString(), today()->toDateString());
    }

    public function period(): string
    {
        return 'من ' . $this->period_from->toDateString() . ' إلى ' . $this->period_to->toDateString();
    }

    /** @return BelongsTo<ComplianceItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ComplianceItem::class, 'item_id');
    }
}
