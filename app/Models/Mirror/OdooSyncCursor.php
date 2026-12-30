<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** مؤشّرُ الاستيراد لحسابٍ وكيان. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooSyncCursor extends Model
{
    use HasUuid;

    protected $table = 'odoo_sync_cursors';

    protected $guarded = ['id'];
}
