<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** أمرُ بيعٍ مستورد — لا يُحرَّر. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooSalesOrder extends Model
{
    use HasUuid;

    protected $table = 'odoo_sales_orders';

    protected $guarded = ['id'];
}
