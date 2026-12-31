<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * رسالةٌ من مزوّدٍ دخلت. ما قالته مختومٌ حتى ينتهي عملُها، وما صار من أمرها يبقى.
 *
 * @property int $id
 * @property string $company_id
 * @property int $connect_hook_id
 * @property string $connect_source_id
 * @property string $once
 * @property string $digest
 * @property string $kind
 * @property ?string $sealed
 * @property int $bytes
 * @property int $times
 * @property ?\Carbon\CarbonImmutable $said_at
 * @property ?\Carbon\CarbonImmutable $received_at
 * @property string $state
 * @property ?string $why
 * @property ?string $detail
 * @property int $tries
 * @property ?\Carbon\CarbonImmutable $due_at
 * @property ?string $lease
 * @property ?\Carbon\CarbonImmutable $lease_until
 * @property ?string $dataset
 * @property ?string $key
 * @property ?array<string, int> $came
 * @property ?\Carbon\CarbonImmutable $worked_at
 * @property ?string $again_by
 * @property ?\Carbon\CarbonImmutable $again_at
 * @property ?string $again_why
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectDelivery.php
 */
class ConnectDelivery extends Model
{
    public const WAITING = 'waiting';

    public const WORKING = 'working';

    public const DONE = 'done';

    /** من نوعٍ أو عن مصدرٍ لم يسأل عنه أحدٌ هنا */
    public const NOT_FOR_US = 'not_for_us';

    /** لا يجوز أن يُقرأ شيءٌ الآن. تمضي وحدَها */
    public const HELD_BACK = 'held_back';

    /** فشلت مرّاتٍ كثيرةً وتنتظر شخصاً */
    public const SET_ASIDE = 'set_aside';

    /** أُخذ مصدرُها قبل أن يأتي دورُها */
    public const DROPPED = 'dropped';

    public const LIVE = [self::WAITING, self::WORKING, self::HELD_BACK];

    public $timestamps = false;

    protected $table = 'connect_deliveries';

    protected $guarded = ['id'];

    protected $hidden = ['sealed', 'once', 'digest'];

    protected $attributes = ['state' => self::WAITING, 'tries' => 0, 'times' => 1];

    protected $casts = [
        'sealed' => 'encrypted', 'bytes' => 'integer', 'times' => 'integer', 'tries' => 'integer', 'came' => 'array',
        'said_at' => Moment::class, 'received_at' => Moment::class, 'due_at' => Moment::class, 'lease_until' => Moment::class, 'worked_at' => Moment::class, 'again_at' => Moment::class,
    ];

    /** @return BelongsTo<ConnectHook, $this> */
    public function hook(): BelongsTo
    {
        return $this->belongsTo(ConnectHook::class, 'connect_hook_id');
    }

    /** @return BelongsTo<ConnectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ConnectSource::class, 'connect_source_id');
    }
}
