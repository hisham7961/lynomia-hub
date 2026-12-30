<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** دفعة. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooPayment extends Model
{
    use HasUuid;

    protected $table = 'odoo_payments';

    protected $guarded = ['id'];
}
