<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** ضريبةٌ في دفاتر شركة كما عُرّفت في أودو. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooTax extends Model
{
    use HasUuid;

    protected $table = 'odoo_taxes';

    protected $guarded = ['id'];
}
