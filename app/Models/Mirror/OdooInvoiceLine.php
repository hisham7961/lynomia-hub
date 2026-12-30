<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** بندُ فاتورة. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooInvoiceLine extends Model
{
    use HasUuid;

    protected $table = 'odoo_invoice_lines';

    protected $guarded = ['id'];
}
