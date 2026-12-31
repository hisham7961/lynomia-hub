<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * سطرٌ لكلِّ مرّةٍ تغيّر فيها شيءٌ من حساب: ما هو، ومن، ومن أيِّ حالٍ إلى أيّها. يُزاد عليه ولا يُعدَّل، ولا سرَّ فيه ولا جزءَ من سرّ.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property string $what
 * @property ?string $state_before
 * @property string $state_after
 * @property ?array<string, mixed> $facts
 * @property ?string $by
 * @property ?\Carbon\CarbonImmutable $at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectChange.php
 */
class ConnectChange extends Model
{
    public $timestamps = false;

    protected $table = 'connect_changes';

    protected $guarded = ['id'];

    protected $casts = ['facts' => 'array', 'at' => Moment::class];

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }
}
