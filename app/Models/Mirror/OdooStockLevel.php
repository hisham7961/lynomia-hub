<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** كميّةُ صنفٍ في موقع. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooStockLevel extends Model
{
    use HasUuid;

    protected $table = 'odoo_stock_levels';

    protected $guarded = ['id'];
}
