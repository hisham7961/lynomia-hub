<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * ورقةُ جدوى لفرصةٍ في `ideas`. كلُّ تغييرٍ نسخةٌ بعدها
 *
 * @property string $id
 * @property string $idea_id
 * @property string $company_id
 * @property int $version
 * @property ?string $currency
 * @property ?int $months
 * @property ?numeric-string $gain_low
 * @property ?numeric-string $cost_high
 * @property ?string $figures_from
 * @property ?string $serves
 * @property ?string $objective_id
 * @property ?string $risk
 * @property ?string $risk_likelihood
 * @property ?string $risk_effect
 * @property ?string $known
 * @property ?string $unknown
 * @property ?string $find_out
 * @property ?string $written_by
 */
class OpportunityPaper extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['gain_low' => 'decimal:3', 'cost_high' => 'decimal:3'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('نسخةُ الورقة لا تُعدَّل، بل تُكتب نسخةٌ بعدها'));
        static::deleting(fn () => throw new \LogicException('نسخةُ الورقة لا تُحذف'));
    }
}
