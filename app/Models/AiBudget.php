<?php

namespace App\Models;

use App\Support\Ai\Governance\AiBudgets;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * **تعريفُ ميزانيّةٍ أو حصّة** (المرحلة ٤ · P4-W4).
 *
 * **والعدّادُ ليس هنا** بل في `AiBudgetPeriod`: التعريفُ قرارُ إنسانٍ يُدقَّق،
 * والعدّادُ رقمٌ يتغيّر آلافَ المرّات. وخلطُهما في صفٍّ واحدٍ كان سيُنتج
 * أثرَ تدقيقٍ لكلِّ نداءِ توليد — **فيغرق أثرُ القرارِ في ضجيجِ العدّ**.
 */
class AiBudget extends Model
{
    use HasUuid, Auditable, SoftDeletes;

    protected $table = 'ai_budgets';
    public const MODULE = 'ai_budgets';
    public const DISPLAY = 'label';

    protected $guarded = ['id'];

    protected $casts = [
        'limit_micro'    => 'integer',
        'limit_requests' => 'integer',
        'limit_tokens'   => 'integer',
        'enforce'        => 'boolean',
        'enabled'        => 'boolean',
    ];

    /** معرّفُ نطاق السقف العامّ: قيمةٌ لا فراغ، فيمنع القيدُ الفريدُ تكرارَ مفتاحه */
    public const EVERYTHING = 'all';

    protected static function booted(): void
    {
        static::saving(static function (self $b): void {
            if ($b->scope_type !== 'global' || $b->scope_id === self::EVERYTHING) return;
            // مكرَّرٌ قديمٌ تركته الهجرةُ بلا نطاق: يبقى كما هو، فيُعطَّل ويُحذف ولا يصطدم بالقيد
            if ($b->exists && ! $b->isDirty('key') && self::withTrashed()->where('scope_type', 'global')->where('scope_id', self::EVERYTHING)->where('key', $b->key)->exists()) return;
            $b->scope_id = self::EVERYTHING;
        });
        // سقفُ مهمّةٍ وُضع أو عاد إلى العمل، من أيِّ شاشة: ما سبقه من نداءاتها عليه
        static::saved(static function (self $b): void {
            if ($b->wasRecentlyCreated || $b->wasChanged(['enabled', 'deleted_at'])) AiBudgets::adopt($b);
        });
    }

    /** **الترتيبُ مطلوبٌ صراحةً** — وقائمةٌ بلا `ORDER BY` قرعة */
    public function periods(): HasMany
    {
        return $this->hasMany(AiBudgetPeriod::class, 'budget_id')
            ->orderByDesc('period_key')->orderBy('id');
    }
}
