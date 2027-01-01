<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** سؤالٌ وُجِّه إلى مستشارٍ وجوابُه، أو رأيٌ رفعه */
class AdviserQuestion extends Model
{
    use HasUuid;

    /** آراءٌ محتواها كان في النظام قبلها، فلا تُعدي غيرَها بسريتها */
    public static function repeated(): \Illuminate\Contracts\Database\Query\Builder|array
    {
        return hub_has_col('adviser_questions', 'repeats') ? \Illuminate\Support\Facades\DB::table('adviser_questions')->where('repeats', true)->whereNotNull('attachment_id')->select('attachment_id') : [];
    }

    protected $guarded = ['id'];

    protected $casts = ['repeats' => 'boolean', 'answered_at' => 'datetime', 'withdrawn_at' => 'datetime'];
}
