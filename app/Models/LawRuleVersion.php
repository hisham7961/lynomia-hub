<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalRuleVersion.php
 *
 * ما تقوله القاعدةُ من يومٍ إلى يوم. يوقّعها مؤهَّلٌ ثم يعتمدها شخصٌ ثانٍ، وبعد التوقيع لا يتغيّر فيها حرف. يكتبها `RuleDesk` وحدَه
 *
 * @property string $id
 * @property string $rule_id
 * @property int $no
 * @property string $state
 * @property string $title
 * @property string $statement
 * @property ?array<string, mixed> $expression
 * @property ?array<string, array{label: string, type: string, unit?: ?string}> $inputs
 * @property ?array<string, string> $outcome
 * @property ?list<array{name: string, given: array<string, ?string>, expect: string}> $cases
 * @property ?list<array{source: string, article: string, quote: ?string}> $cites
 * @property ?\Illuminate\Support\Carbon $in_force_from
 * @property ?\Illuminate\Support\Carbon $in_force_to
 * @property ?\Illuminate\Support\Carbon $capped_to
 * @property ?list<string> $hands
 * @property ?array{source: string, read_on: ?string} $drafted ما اقترحه الذكاء، ومن أيِّ مصدر
 * @property ?string $created_by
 * @property ?string $signed_by
 * @property ?\Illuminate\Support\Carbon $signed_at
 * @property ?array{title: string, body: string, licence_no: string} $signed_as
 * @property ?string $qualified_id
 * @property ?string $digest
 * @property ?array<string, ?string> $signed_texts
 * @property ?string $approved_by
 * @property ?\Illuminate\Support\Carbon $approved_at
 * @property ?string $ended_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?string $end_reason
 * @property ?\Illuminate\Support\Carbon $review_at
 * @property ?string $review_why
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property-read ?LawRule $rule
 */
class LawRuleVersion extends Model
{
    use HasUuid;

    public const STATES = ['draft' => 'مسودة', 'signed' => 'وقّعها المؤهَّل، وتنتظر الاعتماد', 'active' => 'معتمدة', 'superseded' => 'حلّت محلَّها نسخةٌ بعدها', 'withdrawn' => 'سُحبت'];

    /** ما يُوقَّع عليه */
    public const SUBSTANCE = ['title', 'statement', 'expression', 'inputs', 'outcome', 'cases', 'cites', 'in_force_from', 'in_force_to'];

    protected $table = 'law_rule_versions';

    protected $guarded = ['id'];

    protected $attributes = ['state' => 'draft'];

    protected $casts = ['no' => 'integer', 'expression' => 'array', 'inputs' => 'array', 'outcome' => 'array', 'cases' => 'array', 'cites' => 'array', 'hands' => 'array', 'signed_as' => 'array', 'signed_texts' => 'array', 'drafted' => 'array',
        'in_force_from' => 'date', 'in_force_to' => 'date', 'capped_to' => 'date', 'signed_at' => 'datetime', 'approved_at' => 'datetime', 'ended_at' => 'datetime', 'review_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $v): void {
            throw_if($v->getOriginal('state') !== 'draft' && $v->state !== 'draft' && $v->isDirty(self::SUBSTANCE), \LogicException::class, 'ما وُقّع لا يُعدَّل، بل تُكتب نسخةٌ بعده');
        });
        static::deleting(function (self $v): void {
            throw_if($v->getOriginal('state') !== 'draft', \LogicException::class, 'لا تُحذف إلا مسودة');
        });
    }

    /** آخرُ يومٍ تسري فيه: ما كُتب فيها، أو ما أنهتها إليه نسخةٌ بعدها */
    public function until(): ?string
    {
        $ends = array_filter([$this->in_force_to?->toDateString(), $this->capped_to?->toDateString()]);

        return $ends === [] ? null : min($ends);
    }

    public function isInForce(string $day): bool
    {
        return $this->state === 'active' && $this->in_force_from !== null && $this->in_force_from->toDateString() <= $day && ($this->until() === null || $this->until() >= $day);
    }

    /** @return BelongsTo<LawRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(LawRule::class, 'rule_id');
    }
}
