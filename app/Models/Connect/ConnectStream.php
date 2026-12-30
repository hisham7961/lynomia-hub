<?php

namespace App\Models\Connect;

use App\Casts\Day;
use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * نوعٌ واحدٌ من مصدرٍ واحد: أيُقرأ وكم مرّة، وإلى أين قُرئ كاملاً.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_source_id
 * @property string $dataset
 * @property bool $is_on
 * @property int $every_minutes
 * @property ?\Carbon\CarbonImmutable $from_day
 * @property ?int $compare_days
 * @property string $state
 * @property ?string $why
 * @property ?\Carbon\CarbonImmutable $mark_at
 * @property ?array<string, mixed> $cursor
 * @property ?list<array{0: ?string, 1: string}> $covers
 * @property ?\Carbon\CarbonImmutable $asked_at
 * @property ?\Carbon\CarbonImmutable $whole_at
 * @property ?\Carbon\CarbonImmutable $told_at
 * @property ?\Carbon\CarbonImmutable $next_at
 * @property ?\Carbon\CarbonImmutable $compare_at
 * @property ?\Carbon\CarbonImmutable $on_since
 * @property ?\Carbon\CarbonImmutable $late_since
 * @property ?\Carbon\CarbonImmutable $holes_looked_at
 * @property ?string $set_by
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectStream.php
 */
class ConnectStream extends Model
{
    /** لم يُقرأ منه شيءٌ كاملاً بعد */
    public const NEVER = 'never';

    public const WELL = 'well';

    /** آخرُ قراءةٍ لم تبلغ نهايتَها */
    public const PARTIAL = 'partial';

    /** آخرُ قراءةٍ لم تأتِ بشيء، ويُعاد */
    public const FAILING = 'failing';

    /** لا يستقيم وحده: يلزمه شخص */
    public const STANDS = 'stands';

    protected $table = 'connect_streams';

    protected $guarded = ['id'];

    protected $attributes = ['is_on' => false, 'state' => self::NEVER];

    protected $casts = [
        'is_on' => 'boolean', 'every_minutes' => 'integer', 'compare_days' => 'integer', 'from_day' => Day::class, 'cursor' => 'array', 'covers' => 'array',
        'mark_at' => Moment::class, 'asked_at' => Moment::class, 'whole_at' => Moment::class, 'told_at' => Moment::class, 'next_at' => Moment::class,
        'compare_at' => Moment::class, 'on_since' => Moment::class, 'late_since' => Moment::class, 'holes_looked_at' => Moment::class,
    ];

    /** @return BelongsTo<ConnectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ConnectSource::class, 'connect_source_id');
    }
}
