<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** فاتورةٌ قال إنسانٌ إنّها من هذا العقد، ومن أيِّ دفعةٍ فيه. مبلغُها يُقرأ منها ولا يُنسخ. يكتبه `TermDesk` وحدَه */
class ContractInvoice extends Model
{
    use HasUuid;

    protected $table = 'contract_invoices';

    protected $guarded = ['id'];

    protected $casts = ['removed_at' => 'datetime'];

    public function scopeLive($q)
    {
        return $q->whereNull('removed_at');
    }
}
