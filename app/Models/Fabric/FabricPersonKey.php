<?php

namespace App\Models\Fabric;

use Illuminate\Database\Eloquent\Model;

/**
 * المفتاحُ الذي تصنع به شركةٌ بصماتِ الأشخاص. مختومٌ في مكانه، ولا يخرج من `Fabric\Intake\Persons`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricPersonKey.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $secret
 */
class FabricPersonKey extends Model
{
    protected $table = 'fabric_person_keys';

    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted'];
}
