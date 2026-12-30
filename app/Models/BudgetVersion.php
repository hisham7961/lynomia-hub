<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** نسخةٌ من موازنة: شهورُها ومن كتبها ومن اعتمدها. والمعتمدةُ لا تُعدَّل، بل تُكتب بعدها نسخة. */
class BudgetVersion extends Model
{
    use HasUuid;

    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';

    public const STATES = [self::DRAFT => 'مسودة', self::SUBMITTED => 'تنتظر الاعتماد', self::APPROVED => 'معتمدة'];

    protected $guarded = ['id'];

    protected $casts = ['authors' => 'array', 'holds_from' => 'date', 'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'number' => 'integer'];

    public function months(): HasMany
    {
        return $this->hasMany(BudgetMonth::class, 'version_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $v) {
            if ($v->getOriginal('state') === self::APPROVED) throw new \LogicException('النسخةُ المعتمدةُ لا تُعدَّل');
        });
    }
}
