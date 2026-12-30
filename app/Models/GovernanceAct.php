<?php

namespace App\Models;

use App\Support\Law\ActDesk;
use App\Support\Law\ActRules;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalGovernanceAct.php
 *
 * محضرٌ رسميّ: ما قرّره الشركاء أو الإدارة، بورقته الموقعة. يُكتب مسودةً، ثم يُعتمد من صفحته فلا يُعدّل بعدها ولا يُحذف
 */
class GovernanceAct extends Model
{
    use Auditable, HasUuid, HasVersions, Searchable, SoftDeletes;

    protected $table = 'legal_acts';

    public const MODULE = 'acts';

    public const DISPLAY = 'title';

    public const DRAFT = 'مسودة';

    public const APPROVED = 'معتمد';

    public const CANCELLED = 'ملغى';

    public const DIVIDEND = 'توزيع أرباح';

    /** ومعها ما يكتبه الاعتمادُ والإلغاءُ وحدَهما، فلا يصلها نموذجٌ ولا استعادةُ نسخة */
    protected $guarded = ['id', 'version', 'created_by', 'approved_by', 'approved_at', 'approved_paper', 'cancelled_by', 'cancelled_at', 'cancel_reason'];

    protected $casts = [
        'decided_on' => 'date', 'effective_on' => 'date', 'amount' => 'decimal:3', 'approved_at' => 'datetime', 'cancelled_at' => 'datetime',
        'tags' => 'array', 'custom' => 'array', 'meta' => 'array', 'archived' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $a) {
            ActRules::check($a);
        });
        static::deleting(function (self $a) {
            ActRules::mayDelete($a);
        });
        static::deleted(function (self $a) {
            ActDesk::drop($a, 'حُذف المحضر');
        });
    }

    /** يُقفل الصفُّ ويُقابَل بما قُرئ: ما اعتُمد بين القراءة والكتابة لا يُكتب فوقه */
    public function save(array $options = []): bool
    {
        return $this->exists ? $this->alone(fn () => parent::save($options)) : parent::save($options);
    }

    public function delete(): ?bool
    {
        return $this->exists ? $this->alone(fn () => parent::delete()) : parent::delete();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function alone(callable $do): mixed
    {
        return DB::transaction(function () use ($do) {
            $now = self::withTrashed()->whereKey($this->getKey())->lockForUpdate()->get(['id', 'version', 'status'])->get(0);
            if ($now === null || (int) $now->version !== (int) $this->getOriginal('version') || $now->status !== $this->getOriginal('status')) {
                throw ValidationException::withMessages(['title' => 'تغيّر المحضرُ بعد أن فتحتَه. افتحه من جديدٍ وراجع ما فيه.']);
            }

            return $do();
        });
    }

    public function isDividend(): bool
    {
        return $this->kind === self::DIVIDEND;
    }

    public function payments()
    {
        return $this->hasMany(LegalDividendPayment::class, 'legal_act_id');
    }

    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }
}
