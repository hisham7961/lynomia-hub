<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * إيقافُ قراءة: لحسابٍ، أو لمزوّدٍ، أو لمجالٍ، أو لشركةٍ كلِّها. وبلا شركةٍ فهو للتنصيب كلِّه.
 * يقوم حتى يقول شخصٌ إنّها تمضي، أو ينقضي الوقتُ الذي سمّاه.
 *
 * @property int $id
 * @property ?string $company_id
 * @property string $scope
 * @property ?string $connect_account_id
 * @property ?string $provider
 * @property ?string $area
 * @property ?string $live_key
 * @property string $why
 * @property ?\Carbon\CarbonImmutable $until
 * @property ?\Carbon\CarbonImmutable $stopped_at
 * @property string $stopped_by
 * @property ?\Carbon\CarbonImmutable $lifted_at
 * @property ?string $lifted_by
 * @property ?string $lifted_why
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectStop.php
 */
class ConnectStop extends Model
{
    /** كلُّ ما في الشركة، أو كلُّ شيءٍ حيث لا شركة */
    public const COMPANY = 'company';

    public const ACCOUNT = 'account';

    public const PROVIDER = 'provider';

    /** متاجر، بنوك، إعلان: ما يقول بيانُ الموصل إنّه له */
    public const AREA = 'area';

    protected $table = 'connect_stops';

    protected $guarded = ['id'];

    protected $casts = ['until' => Moment::class, 'stopped_at' => Moment::class, 'lifted_at' => Moment::class];

    /** @return Builder<static> ما هو قائمٌ الآن */
    public static function standing(): Builder
    {
        return static::query()->where('lifted_at', null)->where(static fn ($either) => $either->whereNull('until')->orWhere('until', '>', now()));
    }

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }
}
