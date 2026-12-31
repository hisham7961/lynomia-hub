<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** كلفةٌ كتبها إنسانٌ على حملة، بعملتها وقبل الضريبة. يكتبه `Support\Marketing\MarketDesk` وحدَه */
class MarketingCost extends Model
{
    use HasUuid;

    protected $table = 'marketing_costs';

    protected $guarded = ['id'];

    protected $casts = ['spent_on' => 'date', 'amount' => 'decimal:3', 'removed_at' => 'datetime'];

    public function scopeLive($q)
    {
        return $q->whereNull('removed_at');
    }
}
