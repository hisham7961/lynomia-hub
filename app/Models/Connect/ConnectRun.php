<?php

namespace App\Models\Connect;

use App\Casts\Day;
use App\Casts\Moment;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * قراءةٌ واحدةٌ لنوعٍ واحد: ما طُلب، وأين بلغت، وما جاء منها.
 * `live_lane` = مسارُها ما دامت قائمة، فلا تقوم في مسارٍ واحدٍ اثنتان. ورقمُها uuid7: ترتيبُه ترتيبُ الزمن.
 *
 * @property string $id
 * @property string $company_id
 * @property string $connect_source_id
 * @property int $connect_stream_id
 * @property string $connect_account_id
 * @property string $lane
 * @property ?string $live_lane
 * @property string $mode
 * @property ?\Carbon\CarbonImmutable $from_day
 * @property ?\Carbon\CarbonImmutable $to_day
 * @property ?\Carbon\CarbonImmutable $since_at
 * @property ?string $asked_by
 * @property bool $is_believed
 * @property ?int $manifest_version
 * @property string $state
 * @property ?string $why
 * @property ?string $detail
 * @property ?array<string, mixed> $cursor_before
 * @property ?array<string, mixed> $cursor
 * @property int $pages
 * @property int $rows_seen
 * @property int $rows_fresh
 * @property int $rows_changed
 * @property int $rows_same
 * @property int $rows_older
 * @property int $rows_gone
 * @property int $rows_refused
 * @property ?int $told_total
 * @property ?array<string, mixed> $told
 * @property int $slices
 * @property int $tries
 * @property int $seconds
 * @property ?\Carbon\CarbonImmutable $due_at
 * @property ?string $lease
 * @property ?\Carbon\CarbonImmutable $lease_until
 * @property ?\Carbon\CarbonImmutable $began_at
 * @property ?\Carbon\CarbonImmutable $beat_at
 * @property ?\Carbon\CarbonImmutable $read_at
 * @property ?\Carbon\CarbonImmutable $ended_at
 * @property ?string $stopped_by
 * @property ?string $goes_on_from
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property ?ConnectStream $stream
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectRun.php
 */
class ConnectRun extends Model
{
    use HasUuids;

    /** الجديدُ منذ آخر مرّة */
    public const NEWS = 'news';

    /** ما مضى: السجلُّ الأوّل، أو أيّامٌ طلبها شخص، أو مقارنة، أو صفوفٌ يُعاد طلبُها */
    public const PAST = 'past';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const WHOLE = 'whole';

    /** جاء شيءٌ وينقص جزء */
    public const PARTIAL = 'partial';

    public const FAILED = 'failed';

    /** أوقفها شخصٌ أو ما لا يجوز معه سؤال، ومكانُها محفوظ */
    public const STOPPED = 'stopped';

    /** ما يحفظ مكانَه: واحدةٌ في كلِّ مسار */
    public const LIVE = [self::QUEUED, self::RUNNING, self::STOPPED];

    protected $table = 'connect_runs';

    protected $guarded = [];

    protected $attributes = [
        'state' => self::QUEUED, 'is_believed' => false, 'pages' => 0, 'slices' => 0, 'tries' => 0, 'seconds' => 0,
        'rows_seen' => 0, 'rows_fresh' => 0, 'rows_changed' => 0, 'rows_same' => 0, 'rows_older' => 0, 'rows_gone' => 0, 'rows_refused' => 0,
    ];

    protected $casts = [
        'from_day' => Day::class, 'to_day' => Day::class, 'is_believed' => 'boolean', 'cursor' => 'array', 'cursor_before' => 'array', 'told' => 'array', 'manifest_version' => 'integer',
        'pages' => 'integer', 'slices' => 'integer', 'tries' => 'integer', 'seconds' => 'integer', 'told_total' => 'integer',
        'rows_seen' => 'integer', 'rows_fresh' => 'integer', 'rows_changed' => 'integer', 'rows_same' => 'integer', 'rows_older' => 'integer', 'rows_gone' => 'integer', 'rows_refused' => 'integer',
        'since_at' => Moment::class, 'due_at' => Moment::class, 'lease_until' => Moment::class, 'began_at' => Moment::class, 'beat_at' => Moment::class, 'read_at' => Moment::class, 'ended_at' => Moment::class,
    ];

    protected static function booted(): void
    {
        static::saving(static function (self $run): void {
            $run->live_lane = $run->isLive() ? $run->lane : null;
        });
    }

    public function isLive(): bool
    {
        return in_array($this->state, self::LIVE, true);
    }

    /** القراءةُ مقفلةً كما هي الآن، ونوعُها قبلها: بهذا الترتيب يقفلهما كلُّ من يطلبها أو يحملها أو يوقفها. أوّلُ ما في معاملة */
    public static function locked(self $run): self
    {
        ConnectStream::query()->whereKey($run->connect_stream_id)->lockForUpdate()->pluck('id');

        return self::query()->lockForUpdate()->findOrFail($run->id);
    }

    /** آخرُ قراءةٍ كاملةٍ من نوعٍ جاءت فيها صفوف، فتقول ما حملته وما لم تحمله. وما أُعيد طلبُه صفّاً صفّاً ليس صورةً للنوع */
    public static function lastThatTold(int $stream, ?string $except = null): ?self
    {
        return self::query()->where('connect_stream_id', $stream)->when($except !== null, static fn ($its) => $its->whereKeyNot($except))->where('state', self::WHOLE)->where('mode', '<>', 'replay')
            ->whereNotNull('told->missing')->orderByDesc('ended_at')->orderByDesc('id')->first();
    }

    /** @return BelongsTo<ConnectStream, $this> */
    public function stream(): BelongsTo
    {
        return $this->belongsTo(ConnectStream::class, 'connect_stream_id');
    }

    /** @return BelongsTo<ConnectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ConnectSource::class, 'connect_source_id');
    }
}
