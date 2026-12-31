<?php

namespace App\Models\Fabric;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * قرارٌ واحد: كم يبقى نوعٌ عند شركة. كلُّ تغييرٍ نسخةٌ جديدة، والأخيرةُ تسري. بلا أيّامٍ = يبقى بلا نهاية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricKeepRule.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $dataset
 * @property int $version
 * @property ?int $days
 * @property string $why
 * @property ?string $set_by
 * @property \Illuminate\Support\Carbon $set_at
 * @property-read ?User $setBy
 */
class FabricKeepRule extends Model
{
    public $timestamps = false;

    protected $table = 'fabric_keep_rules';

    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'days' => 'integer', 'set_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by');
    }
}
