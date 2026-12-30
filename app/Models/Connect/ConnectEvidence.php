<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * أنّ موصلاً قرأ شيئاً عند مزوّد، من حساب تجربةٍ أو حقيقيّ، وأنّ شخصاً نظر فيما جاء ووجده صحيحاً. يخصّ البيانَ ببصمته: بيانٌ آخرُ يُرى من جديد.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property string $provider
 * @property int $manifest_version
 * @property string $manifest_digest
 * @property string $kind
 * @property string $dataset
 * @property int $rows
 * @property ?\Carbon\CarbonImmutable $seen_at
 * @property string $confirmed_by
 * @property ?\Carbon\CarbonImmutable $confirmed_at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectEvidence.php
 */
class ConnectEvidence extends Model
{
    public const SANDBOX = 'sandbox';

    public const LIVE = 'live';

    protected $table = 'connect_evidence';

    protected $guarded = ['id'];

    protected $casts = ['manifest_version' => 'integer', 'rows' => 'integer', 'seen_at' => Moment::class, 'confirmed_at' => Moment::class];

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }
}
