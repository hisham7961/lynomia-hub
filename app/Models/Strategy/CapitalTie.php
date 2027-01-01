<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * صلةٌ بين خيارين لرأس المال. تنتهي ولا تُحذف
 *
 * @property int $id
 * @property string $first_id
 * @property string $second_id
 * @property string $kind
 * @property ?string $note
 * @property string $made_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property CapitalOption $first
 * @property CapitalOption $second
 */
class CapitalTie extends Model
{
    protected $table = 'strategic_capital_ties';

    protected $guarded = ['id'];

    protected $casts = ['ended_at' => 'datetime'];

    /** @return BelongsTo<CapitalOption, $this> */
    public function first(): BelongsTo
    {
        return $this->belongsTo(CapitalOption::class, 'first_id');
    }

    /** @return BelongsTo<CapitalOption, $this> */
    public function second(): BelongsTo
    {
        return $this->belongsTo(CapitalOption::class, 'second_id');
    }
}
