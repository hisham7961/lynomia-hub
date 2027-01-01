<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * حسابُ مزوّد دخولٍ مربوطٌ بحسابٍ هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FederatedIdentity.php
 *
 * @property string $id
 * @property string $user_id
 * @property string $issuer
 * @property ?string $subject_hash  يفرغ حين يُفكّ الربط
 * @property ?string $hint
 * @property ?Carbon $last_used_at
 * @property ?Carbon $ended_at
 * @property ?Carbon $created_at
 */
class SsoIdentity extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $hidden = ['subject_hash'];

    protected $casts = ['last_used_at' => 'datetime', 'ended_at' => 'datetime'];

    public static function mark(string $issuer, string $subject): string
    {
        return hash('sha256', $issuer . "\n" . $subject);
    }
}
