<?php

namespace App\Models\Connect;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * مضيفٌ كتبه شخصٌ باليد لنظامٍ يشغّلونه هم. لا يُسأل قبل أن يعتمده شخصٌ آخر، وكلاهما في الشركة نفسِها.
 * `live_host` = المضيفُ ما دام مطلوباً أو معتمداً.
 *
 * @property int $id
 * @property string $company_id
 * @property string $host
 * @property ?string $live_host
 * @property string $why
 * @property string $state
 * @property ?\Carbon\CarbonImmutable $asked_at
 * @property string $asked_by
 * @property ?\Carbon\CarbonImmutable $decided_at
 * @property ?string $decided_by
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectHost.php
 */
class ConnectHost extends Model
{
    public const ASKED = 'asked';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const TAKEN_BACK = 'taken_back';

    protected $table = 'connect_hosts';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::ASKED];

    protected $casts = ['asked_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];

    protected static function booted(): void
    {
        static::saving(static function (self $host): void {
            $host->live_host = in_array($host->state, [self::ASKED, self::APPROVED], true) ? $host->host : null;
        });
    }
}
