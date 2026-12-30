<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** تسويةُ سطرين بيومها. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooReconcile extends Model
{
    use HasUuid;

    protected $table = 'odoo_reconciles';

    protected $guarded = ['id'];
}
