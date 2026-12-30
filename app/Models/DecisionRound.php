<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** جولةٌ من قرار: خياراتُه وما يُتوقَّع منه. ما اعتُمد منها لا يُعدَّل، بل تُكتب جولةٌ بعده */
class DecisionRound extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $attributes = ['round' => 1, 'state' => 'draft', 'higher_is_better' => true, 'tolerance' => '10'];

    protected $casts = ['cash_available' => 'decimal:3', 'before_value' => 'decimal:3', 'expected_value' => 'decimal:3',
        'actual_value' => 'decimal:3', 'tolerance' => 'decimal:2', 'higher_is_better' => 'boolean', 'review_on' => 'date',
        'agreed' => 'array', 'agreed_at' => 'datetime', 'outcome_at' => 'datetime'];

    /** ما يُكتب بعد الاعتماد، وكلُّ ما عداه مجمَّد */
    private const AFTER = ['state', 'actual_value', 'outcome', 'outcome_note', 'outcome_by', 'outcome_at', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('state') !== 'draft' && array_diff(array_keys($m->getDirty()), self::AFTER)) {
                throw new \LogicException('جولةٌ معتمدة لا تُعدَّل');
            }
        });
        static::deleting(fn () => throw new \LogicException('جولةُ القرار لا تُحذف'));
    }

    public function options(): HasMany
    {
        $many = $this->hasMany(DecisionOption::class, 'round_id');
        $many->orderBy('pos')->orderBy('id');

        return $many;
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(Decision::class, 'decision_id');
    }
}
