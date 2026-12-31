<?php

namespace App\Models;

use App\Casts\EncryptedOrPlain;
use App\Support\Law\Facts\FactKey;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalEntityFact.php
 *
 * حقيقةٌ عن كيانٍ أو عن شركة، من يومٍ إلى يوم، ولها مصدرٌ ودرجة. لا تُعدَّل: يكتبها `FactBook` وحدَه، والتصحيحُ صفٌّ جديد
 *
 * @property string $id
 * @property ?string $legal_entity_id
 * @property ?string $company_id
 * @property string $fact_key
 * @property ?string $value
 * @property string $provenance
 * @property \Illuminate\Support\Carbon $effective_from
 * @property ?\Illuminate\Support\Carbon $effective_to
 * @property ?string $source_module
 * @property ?string $source_id
 * @property ?string $source_note
 * @property ?string $created_by
 * @property ?string $verified_by
 * @property ?\Illuminate\Support\Carbon $verified_at
 * @property ?string $closed_by
 * @property ?string $closing_note
 * @property ?\Illuminate\Support\Carbon $withdrawn_at
 * @property ?string $superseded_by_id
 * @property ?\Illuminate\Support\Carbon $created_at
 */
class LegalEntityFact extends Model
{
    use HasUuid;

    /** درجةُ الحقيقة: من أين عُرفت */
    public const GRADES = ['observed' => 'مرصودة', 'asserted' => 'مقولة', 'proposed' => 'مقترحة من الذكاء', 'verified' => 'متحقَّق منها'];

    /** المقترحةُ لا تدخل حساباً ولا تُقال حقيقة */
    public const PROPOSED = 'proposed';

    protected $table = 'legal_entity_facts';

    protected $guarded = ['id'];

    protected $casts = ['value' => EncryptedOrPlain::class, 'effective_from' => 'date', 'effective_to' => 'date', 'verified_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $f): void {
            throw_if(($f->legal_entity_id === null) === ($f->company_id === null), \LogicException::class, 'الحقيقةُ عن كيانٍ أو عن شركة، أحدهما فقط');
            throw_if($f->effective_to !== null && $f->effective_to->lt($f->effective_from), \LogicException::class, 'نهايةُ الحقيقة قبل بدايتها');
        });
        // بلا قيمةٍ راجعة: مستمعٌ يعيد `false` يلغي الحفظَ صامتاً
        static::updating(function (self $f): void {
            throw_if($f->isDirty(['value', 'fact_key', 'effective_from', 'legal_entity_id', 'company_id', 'created_by']), \LogicException::class, 'الحقيقةُ لا تُعدَّل، بل تُصحَّح بصفٍّ جديد');
        });
        static::deleting(fn () => throw new \LogicException('الحقيقةُ لا تُحذف، بل تُسحب بسببها'));
    }

    /** @return array<string, string> ما كُتب، أو فراغٌ لما لا يُقرأ بمفتاح التطبيق القائم */
    public function said(): array
    {
        $v = json_decode((string) $this->value, true);

        return is_array($v) ? array_map('strval', $v) : [];
    }

    /** البندُ الذي تقول عنه: مفتاحُها، و«ليس له فرع» عن الفروع */
    public function subject(): string
    {
        return in_array($this->fact_key, FactKey::NONE, true) ? $this->said()['what'] ?? $this->fact_key : $this->fact_key;
    }

    public function isReadable(): bool
    {
        return is_array(json_decode((string) $this->value, true));
    }

    /** ما يُحسب به: لم يُسحب، وليس مقترحاً */
    public function scopeStated($q)
    {
        return $q->whereNull('withdrawn_at')->where('provenance', '!=', self::PROPOSED);
    }

    /** ما كان قائماً في ذلك اليوم */
    public function scopeOnDay($q, string $day)
    {
        return $q->whereDate('effective_from', '<=', $day)->where(fn ($w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day));
    }

    public function from(): string
    {
        return $this->effective_from->toDateString();
    }

    public function to(): ?string
    {
        return $this->effective_to?->toDateString();
    }

    /** @return BelongsTo<LegalEntity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
