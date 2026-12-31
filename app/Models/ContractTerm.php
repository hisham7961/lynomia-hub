<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/ContractTerm.php
 *
 * بندٌ من عقدٍ بمقطعه. ما تُحقّق منه لا يُعاد كتابتُه: يُستبدل أو يُنهى. يكتبه `TermDesk` وحدَه
 */
class ContractTerm extends Model
{
    use HasUuid;

    protected $table = 'contract_terms';

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:3', 'due_on' => 'date', 'days' => 'integer', 'page' => 'integer', 'is_matched' => 'boolean', 'decided_at' => 'datetime', 'closed_at' => 'datetime'];
}
