<?php

namespace App\Models\Connect;

use Illuminate\Database\Eloquent\Model;

/**
 * مفاتيحُ ما جاءت به صفحةٌ من قراءة، تبقى حتى تنتهي: ما ليس بينها ذهب من المصدر.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_run_id
 * @property list<string> $keys
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectRunKeys.php
 */
class ConnectRunKeys extends Model
{
    public $timestamps = false;

    protected $table = 'connect_run_keys';

    protected $guarded = ['id'];

    protected $casts = ['keys' => 'array'];
}
