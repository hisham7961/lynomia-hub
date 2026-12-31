<?php

namespace App\Models\Fabric;

use Illuminate\Database\Eloquent\Model;

/**
 * شيءٌ واحدٌ أيّاً كان من يذكره: بيعٌ أو صنفٌ أو عميلٌ أو تحويل. لا اسمَ له هنا: يُقرأ من موضعه بحقِّ قارئه.
 * يكتبه `App\Support\Fabric\Identity` وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricEntity.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $kind
 * @property string $state
 * @property ?int $joined_into_id
 * @property int $lock_version
 * @property string $made_at
 */
class FabricEntity extends Model
{
    public const STANDS = 'stands';

    public const JOINED = 'joined';

    /** `connect_source_id` في جدول الأدوار لهذه هو رقمُ الشركة */
    public const KINDS = ['order' => 'الطلبات', 'product' => 'الأصناف', 'customer' => 'العملاء', 'transfer' => 'التحويلات'];

    /** ما يلزم من يقرؤه من مجالات `FactScope` */
    public const AREAS = ['order' => ['selling'], 'product' => ['selling'], 'customer' => ['selling'], 'transfer' => ['payments', 'bank']];

    public $timestamps = false;

    protected $table = 'fabric_entities';

    protected $guarded = ['*'];

    protected $casts = ['joined_into_id' => 'integer', 'lock_version' => 'integer'];
}
