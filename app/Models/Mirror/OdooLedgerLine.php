<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** سطرُ دفتر. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooLedgerLine extends Model
{
    use HasUuid;

    protected $table = 'odoo_ledger_lines';

    protected $guarded = ['id'];
}
