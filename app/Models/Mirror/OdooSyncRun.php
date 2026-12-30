<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** تشغيلةُ استيراد. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooSyncRun extends Model
{
    use HasUuid;

    protected $table = 'odoo_sync_runs';

    protected $guarded = ['id'];
}
