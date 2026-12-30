<?php

namespace App\Models\Fabric;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * حالةٌ واحدةٌ لشيءٍ واحدٍ كما قالها مصدرُه: تُقرأ ولا تُكتب من هنا.
 *
 * يكتبها `Fabric\Intake` وحدَه، ولا يمسّها بعدها إلا `Fabric\Keep`: حين تنتهي مدّةُ حفظها، أو يُنسى شخص. لا مشغّلاتِ
 * في القاعدة، فالمنعُ هنا وفي `FabricWritesTest` الذي يُسقط كلَّ كاتبٍ آخر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricRecord.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_source_id
 * @property string $dataset
 * @property string $key
 * @property int $revision
 * @property string $seen_at
 * @property string $taken_at
 * @property string $digest
 * @property array<string, mixed> $body
 * @property bool $is_gone
 * @property bool $is_ours
 * @property ?string $live_key
 * @property ?string $person
 * @property string $read_by
 * @property int $version
 * @property ?string $run
 * @property string $mode
 */
class FabricRecord extends Model
{
    public $timestamps = false;

    protected $table = 'fabric_records';

    protected $guarded = ['*'];

    protected $casts = ['revision' => 'integer', 'body' => 'array', 'is_gone' => 'boolean', 'is_ours' => 'boolean', 'version' => 'integer'];

    public function newEloquentBuilder($query): KeptBuilder
    {
        return new KeptBuilder($query);
    }

    protected static function booted(): void
    {
        $refuse = static fn () => throw new LogicException(KeptBuilder::WHY);
        static::saving($refuse);
        static::deleting($refuse);
    }
}
