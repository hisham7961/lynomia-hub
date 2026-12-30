<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** ورقةُ جدوى لفرصةٍ في `ideas`. كلُّ تغييرٍ نسخةٌ بعدها */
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
