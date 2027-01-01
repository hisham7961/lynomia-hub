<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * سطرٌ مُعلَّمٌ تبدّل بين قراءتين: ما كان وما صار، بلا تنبيه. يبقى وإن رُفعت العلامة
 *
 * @property string $id
 * @property string $source_id
 * @property string $was
 * @property string $now
 * @property Carbon $seen_at
 * @property ?list<string> $rules
 */
class LawSourceMove extends Model
{
    use HasUuid;

    protected $table = 'law_source_moves';

    protected $guarded = ['id'];

    protected $casts = ['seen_at' => 'datetime', 'rules' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('ما قاله المصدرُ يبقى كما رُصد'));
        static::deleting(fn () => throw new \LogicException('ما قاله المصدرُ لا يُحذف'));
    }
}
