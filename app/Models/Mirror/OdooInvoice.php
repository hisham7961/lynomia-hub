<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** فاتورةٌ مستوردة — ليست من `fin_documents` ولا تُجمع معها. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooInvoice extends Model
{
    use HasUuid;

    protected $table = 'odoo_invoices';

    protected $guarded = ['id'];
}
