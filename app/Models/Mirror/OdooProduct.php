<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** صنفُ بيعٍ في المصدر — غيرُ كتالوج الأجهزة `products`. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooProduct extends Model
{
    use HasUuid;

    protected $table = 'odoo_products';

    protected $guarded = ['id'];
}
