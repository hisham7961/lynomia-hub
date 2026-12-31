<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalDividendPayment.php
 *
 * ما دُفع لمالكٍ من أرباحٍ وُزّعت بمحضر: مستندُ صرفٍ قائمٌ يُقرأ مبلغُه منه، أو مبلغٌ بعملة المحضر ومرجعُه. يكتبه `Dividends` وحدَه
 */
class LegalDividendPayment extends Model
{
    use HasUuid;

    protected $table = 'legal_dividend_payments';

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:3', 'paid_on' => 'date', 'removed_at' => 'datetime'];

    public function scopeLive($q)
    {
        return $q->whereNull('removed_at');
    }
}
