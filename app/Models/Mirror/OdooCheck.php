<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * مقارنةُ شهرٍ مغلقٍ من المستورد بما يقوله أودو. القراءةُ للشاشات عبر `App\Support\Sources\MirrorScope` حصراً.
 *
 * @property string $id
 * @property string $connection_id
 * @property string $odoo_company_id
 * @property string $measure
 * @property string $from_day
 * @property string $to_day
 * @property string $status
 * @property ?string $reason
 * @property ?int $source_count
 * @property ?int $mirror_count
 * @property ?array<int, array{key: string, source: string, mirror: string}> $totals
 * @property int $missing
 * @property int $extra
 * @property int $changed
 * @property ?string $complete_through_utc
 * @property string $checked_at
 */
class OdooCheck extends Model
{
    use HasUuid;

    protected $table = 'odoo_checks';

    protected $guarded = ['id'];

    protected $casts = ['totals' => 'array'];
}
