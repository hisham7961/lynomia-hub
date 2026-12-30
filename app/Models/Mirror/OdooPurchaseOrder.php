<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** أمرُ شراء. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooPurchaseOrder extends Model
{
    use HasUuid;

    protected $table = 'odoo_purchase_orders';

    protected $guarded = ['id'];
}
