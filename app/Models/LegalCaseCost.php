<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalCost.php
 *
 * سطرٌ من كلفة قضية: مستندٌ ماليٌّ قائمٌ يُقرأ مبلغُه منه ولا يُنسخ، أو ما دُفع بلا مستند بمبلغه. يكتبه `CaseCosts` وحدَه
 */
class LegalCaseCost extends Model
{
    use HasUuid;

    protected $table = 'legal_case_costs';

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:3', 'spent_on' => 'date', 'stands_apart' => 'boolean', 'removed_at' => 'datetime'];

    public function scopeLive($q)
    {
        return $q->whereNull('removed_at');
    }

    public function document()
    {
        return $this->belongsTo(FinDocument::class, 'fin_document_id');
    }
}
