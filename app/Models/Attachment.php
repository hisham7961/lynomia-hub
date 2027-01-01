<?php

namespace App\Models;

use App\Support\Platform\Approvals\ApprovalLife;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Attachment extends Model
{
    use HasUuid, SoftDeletes;

    /** أعمدةُ السرية المهنية: يكتبها `App\Support\Documents\Privilege` وحدَه، ولا تظهر في جواب واجهة */
    public const PRIVILEGE = ['privileged_at', 'privileged_by', 'privilege_reason', 'privileged_for_case_id'];

    protected $guarded = ['id', ...self::PRIVILEGE];
    protected $hidden = self::PRIVILEGE;
    protected $casts = ['scanned_at' => 'datetime', 'size' => 'integer', 'version' => 'integer',
                        'issued_at' => 'date', 'expires_at' => 'date', 'privileged_at' => 'datetime'];

    /** مرفقُ طلب الموافقة من محتواه: إضافتُه وحذفُه واستعادتُه تعديلٌ في الطلب (`ApprovalLife::papers`) */
    protected static function booted(): void
    {
        static::saved(function (self $f): void {
            if ($f->wasRecentlyCreated || $f->wasChanged(['checksum', 'deleted_at'])) ApprovalLife::papers($f);
        });
        static::created(fn (self $f) => \App\Support\Platform\Outward\PortalDoor::file($f, true));
        static::updated(fn (self $f) => \App\Support\Platform\Outward\PortalDoor::file($f, false));
        static::deleted(function (self $f): void { ApprovalLife::papers($f, true); });
    }

    /** لا تُسمِّها isClean — تتصادم مع Model::isClean($attributes) وتُفجّر التحميل */
    public function avClean(): bool
    {
        return $this->av_status === 'clean';
    }
}
