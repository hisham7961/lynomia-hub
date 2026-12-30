<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * تشغيلةُ استيراد. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً.
 *
 * @property string $id
 * @property string $connection_id
 * @property string $entity
 * @property string $status
 * @property int $read_count
 * @property int $created_count
 * @property int $updated_count
 * @property int $skipped_count
 * @property ?string $error
 * @property mixed $started_at
 * @property mixed $finished_at
 */
class OdooSyncRun extends Model
{
    use HasUuid;

    protected $table = 'odoo_sync_runs';

    protected $guarded = ['id'];
}
