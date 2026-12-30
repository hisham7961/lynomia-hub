<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * صفٌّ وصل من أودو ولم يُحفظ بعد: رقمُه وسببُه، وتُعاد محاولتُه في كلِّ تشغيلة.
 *
 * @property string $id
 * @property string $connection_id
 * @property string $entity
 * @property int $odoo_id
 * @property string $code
 * @property int $attempts
 */
class OdooSyncReject extends Model
{
    use HasUuid;

    protected $table = 'odoo_sync_rejects';

    protected $guarded = ['id'];
}
