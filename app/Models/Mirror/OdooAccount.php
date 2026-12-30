<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** حسابٌ في دفتر شركة. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooAccount extends Model
{
    use HasUuid;

    protected $table = 'odoo_accounts';

    protected $guarded = ['id'];
}
