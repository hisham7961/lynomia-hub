<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * مؤشّرُ الاستيراد لحسابٍ وكيان. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً.
 *
 * @property string $id
 * @property string $connection_id
 * @property string $entity
 * @property ?string $cursor_write_utc
 * @property ?int $cursor_odoo_id
 * @property ?string $window_from_utc
 * @property ?string $complete_through_utc
 * @property ?string $first_completed_at
 * @property ?int $source_count
 * @property int $failures
 * @property ?string $last_error
 * @property int $transform_version
 * @property ?string $absent_at
 */
class OdooSyncCursor extends Model
{
    use HasUuid;

    protected $table = 'odoo_sync_cursors';

    protected $guarded = ['id'];
}
