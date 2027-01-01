<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;

/**
 * نصُّ صفحةٍ كما قُرئ في يوم. نسخةٌ جديدةٌ حين يتغيّر النصّ، وإلا يتقدّم يومُ آخر قراءة
 *
 * @property int $id
 * @property string $page_id
 * @property string $company_id
 * @property string $url
 * @property string $url_key
 * @property ?string $title
 * @property string $print
 * @property string $text
 * @property bool $cut
 * @property int $unsure
 * @property ?array<string, int> $unsure_why
 * @property ?list<array{text: string, numbers: list<string>, currencies?: list<string>}> $stated ما أعلنته بياناً عند آخر قراءة
 * @property ?\Illuminate\Support\Carbon $left_at متى لم يعد هذا العنوانُ يُقرأ
 * @property \Illuminate\Support\Carbon $first_read_at
 * @property \Illuminate\Support\Carbon $last_read_at
 */
class PageVersion extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['cut' => 'boolean', 'unsure' => 'integer', 'unsure_why' => 'array', 'stated' => 'array', 'left_at' => 'datetime', 'first_read_at' => 'datetime', 'last_read_at' => 'datetime'];
}
