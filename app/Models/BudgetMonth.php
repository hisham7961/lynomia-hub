<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class BudgetMonth extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['month' => 'date', 'amount' => 'string', 'quantity' => 'string'];
}
