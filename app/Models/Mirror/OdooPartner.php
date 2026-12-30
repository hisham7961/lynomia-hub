<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** طرفٌ في المصدر — الاسمُ والبلدُ فقط. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooPartner extends Model
{
    use HasUuid;

    protected $table = 'odoo_partners';

    protected $guarded = ['id'];
}
