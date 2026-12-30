<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** ملفُّ تقريرٍ يُجهَّز لصاحبه وحده. العملُ في `App\Support\Reports\ReportExporter` */
class ReportExport extends Model
{
    use HasUuid;

    public const PREPARING = 'preparing';
    public const READY = 'ready';
    public const STOPPED = 'stopped';

    protected $guarded = ['id'];

    protected $casts = ['page' => 'integer', 'rows' => 'integer', 'total' => 'integer', 'bytes' => 'integer', 'held_until' => 'datetime', 'expires_at' => 'datetime'];
}
