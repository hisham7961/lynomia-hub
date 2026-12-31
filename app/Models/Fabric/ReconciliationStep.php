<?php

namespace App\Models\Fabric;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * خطوةٌ في حالة: ما تحرّك، ومن حرّكه ولماذا. بلا `made_by` = المطابقةُ نفسُها. لا تُعدَّل ولا تُمحى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricCaseStep.php
 *
 * @property int $id
 * @property string $company_id
 * @property int $reconciliation_case_id
 * @property string $what
 * @property string $state
 * @property string $reason
 * @property ?string $expected
 * @property ?string $observed
 * @property ?string $made_by
 * @property ?string $why
 * @property string $made_at
 * @property-read ?User $madeBy
 */
class ReconciliationStep extends Model
{
    public $timestamps = false;

    protected $table = 'reconciliation_steps';

    protected $guarded = ['*'];

    protected $casts = ['reconciliation_case_id' => 'integer'];

    /** @return BelongsTo<User, $this> */
    public function madeBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }
}
