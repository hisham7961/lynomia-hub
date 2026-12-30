<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** بندُ أمر شراء. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooPurchaseOrderLine extends Model
{
    use HasUuid;

    protected $table = 'odoo_purchase_order_lines';

    protected $guarded = ['id'];
}
