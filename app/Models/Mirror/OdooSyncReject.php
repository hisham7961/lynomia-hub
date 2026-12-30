<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** صفٌّ وصل من أودو ولم يُحفظ بعد: رقمُه وسببُه، وتُعاد محاولتُه في كلِّ تشغيلة. */
class OdooSyncReject extends Model
{
    use HasUuid;

    protected $table = 'odoo_sync_rejects';

    protected $guarded = ['id'];
}
