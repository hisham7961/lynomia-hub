<?php

namespace App\Models\Fabric;

use Illuminate\Database\Eloquent\Model;

/**
 * مصدرٌ يتكلم في قرار، وترتيبُه: ما ذكره اثنان يُحسب بقول الأسبق.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricAuthorityVoice.php
 *
 * @property int $id
 * @property string $company_id
 * @property int $fabric_authority_id
 * @property string $connect_source_id
 * @property int $place
 */
class FabricAuthorityVoice extends Model
{
    public $timestamps = false;

    protected $table = 'fabric_authority_voices';

    protected $guarded = ['*'];

    protected $casts = ['fabric_authority_id' => 'integer', 'place' => 'integer'];
}
