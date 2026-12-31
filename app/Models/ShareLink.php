<?php

namespace App\Models;

use App\Support\Documents\Privilege;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** رابط مشاركة في غرفة البيانات */
class ShareLink extends Model
{
    use HasUuid;

    protected $table = 'share_links';
    protected $guarded = ['id'];
    public $timestamps = false;

    protected $casts = [
        'no_download' => 'boolean',
        'revoked'     => 'boolean',
        'expires_at'  => 'datetime',
        'created_at'  => 'datetime',
    ];

    public function isDead(): bool
    {
        return $this->revoked || ($this->expires_at && now()->gt($this->expires_at));
    }

    /** بصمةُ الملف الذي يحمله الرابط، وتُحفظ إن لم تكن محفوظة */
    public function summed(): ?string
    {
        if (! hub_has_col('share_links', 'checksum')) return null;   // نُشر ولم يُرحَّل بعد
        if ($this->checksum === null && ($sum = Privilege::sum($this->path)) !== null) $this->update(['checksum' => $sum]);

        return $this->checksum;
    }
}
