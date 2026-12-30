<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** بندُ أمر بيع. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooSalesOrderLine extends Model
{
    use HasUuid;

    protected $table = 'odoo_sales_order_lines';

    protected $guarded = ['id'];
}
