<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** وحدةُ قياسٍ في المصدر وحجمُها ضمن فئتها. القراءةُ عبر `App\Support\Metrics\Commerce\Units` وحدَه. */
class OdooUom extends Model
{
    use HasUuid;

    protected $table = 'odoo_uoms';

    protected $guarded = ['id'];
}
