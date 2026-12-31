<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** فاتورةٌ قال إنسانٌ إنّها من كلفة الحملة أو من مبيعاتها. مبلغُها يُقرأ منها ولا يُنسخ. يكتبه `Support\Marketing\MarketDesk` وحدَه */
class MarketingLink extends Model
{
    use HasUuid;

    protected $table = 'marketing_links';

    protected $guarded = ['id'];

    protected $casts = ['removed_at' => 'datetime'];

    public function scopeLive($q)
    {
        return $q->whereNull('removed_at');
    }
}
