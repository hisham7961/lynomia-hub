<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * نصُّ مصدرٍ كما كان ساعةَ وُقّعت عليه قاعدة: يُقابَل به نصُّه يومَ الاعتماد. يُكتب ولا يُعدَّل ولا يُحذف
 *
 * @property string $id
 * @property string $source_id
 * @property string $digest
 * @property string $text
 */
class LawSourceText extends Model
{
    use HasUuid;

    protected $table = 'law_source_texts';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('ما وُقّع عليه لا يُعدَّل'));
        static::deleting(fn () => throw new \LogicException('ما وُقّع عليه لا يُحذف'));
    }
}
