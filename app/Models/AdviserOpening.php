<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** فتحُ ورقة: من ومتى ومن أين، وأقرأها أم نزّلها. يُكتب قبل أن تُعطى ولا يتغيّر */
class AdviserOpening extends Model
{
    use HasUuid;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('سجلُّ الفتح لا يتغيّر'));
        static::deleting(fn () => throw new \LogicException('سجلُّ الفتح لا يُمحى'));
    }
}
