<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * العنوانُ الذي يرسل إليه مزوّدٌ رسائلَ مصدرٍ واحد. اسمُه وسرُّه يُعرضان مرّةً لمن أنشأه، ولا تبقى من الاسم إلا بصمتُه.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_source_id
 * @property ?string $live_source
 * @property string $door
 * @property string $ends_with
 * @property ?string $sealed
 * @property ?string $sealed_before
 * @property ?CarbonImmutable $before_until
 * @property ?CarbonImmutable $secret_at
 * @property string $state
 * @property ?CarbonImmutable $opened_at
 * @property int $lock_version
 * @property string $made_by
 * @property ?CarbonImmutable $closed_at
 * @property ?string $closed_by
 * @property ?\Illuminate\Support\Carbon $created_at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectHook.php
 */
class ConnectHook extends Model
{
    /** أُنشئ ولم يُدخَل بعدُ السرُّ الذي يعطيه المزوّد */
    public const WAITS = 'waits';

    public const OPEN = 'open';

    public const PAUSED = 'paused';

    public const CLOSED = 'closed';

    protected $table = 'connect_hooks';

    protected $guarded = ['id'];

    protected $hidden = ['door', 'sealed', 'sealed_before'];

    protected $attributes = ['lock_version' => 1];

    protected $casts = [
        'sealed' => 'encrypted', 'sealed_before' => 'encrypted', 'lock_version' => 'integer',
        'before_until' => Moment::class, 'secret_at' => Moment::class, 'opened_at' => Moment::class, 'closed_at' => Moment::class,
    ];

    protected static function booted(): void
    {
        static::saving(static function (self $hook): void {
            $hook->live_source = $hook->state === self::CLOSED ? null : $hook->connect_source_id;
        });
    }

    /** متى جاءت آخرُ رسالة. تُقرأ من الرسائل نفسِها، فلا يصطفّ سيلٌ منها على صفٍّ واحدٍ هنا */
    public function lastAt(): ?CarbonImmutable
    {
        $last = ConnectDelivery::where('connect_hook_id', $this->id)->max('received_at');

        return $last === null ? null : CarbonImmutable::parse($last, config('app.timezone'));
    }

    /** @return BelongsTo<ConnectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ConnectSource::class, 'connect_source_id');
    }

    /** @return HasMany<ConnectDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(ConnectDelivery::class, 'connect_hook_id');
    }

    /** @return HasMany<ConnectHookRefusal, $this> */
    public function refusals(): HasMany
    {
        return $this->hasMany(ConnectHookRefusal::class, 'connect_hook_id');
    }
}
