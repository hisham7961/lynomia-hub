<?php

namespace App\Models;

use App\Support\Collaboration\NotificationChannels;
use App\Support\Collaboration\QuietHours;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property ?string $user_id
 * @property ?string $kind
 * @property ?string $notification_id
 * @property bool $urgent
 * @property ?Carbon $held_until
 * @property ?string $outward_id
 * @property ?string $outward_for
 * @property ?string $channel
 * @property ?string $target
 */
class OutboxMessage extends Model
{
    use HasUuid;

    protected $table = 'outbox';
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['created_at' => 'datetime', 'delivered_at' => 'datetime', 'held_until' => 'datetime', 'urgent' => 'boolean'];

    /** معرّفُ الطلب الذي صفّ الرسالة — يُملأ آلياً من كل موضع إنشاءٍ بلا لمسه */
    protected static function booted(): void
    {
        static::creating(function (self $m) {
            if ($m->request_id === null && hub_has_col('outbox', 'request_id')) $m->request_id = \App\Support\Platform\Api::requestId();
            if (! hub_has_col('outbox', 'held_until')) foreach (['urgent', 'notification_id', 'held_until'] as $c) $m->offsetUnset($c);   // نشرٌ قبل الترحيل
            if (\App\Support\Platform\Outward\Outward::ready()) \App\Support\Platform\Outward\Outward::stamp($m); else foreach (['outward_id', 'outward_for'] as $c) $m->offsetUnset($c);
        });
    }

    /** ما ينتظر نهايةَ الهدوء: ما يرسله النظامُ من نفسه وليس حرجاً */
    public function scopeWaiting(Builder $q): void
    {
        $q->where('urgent', false)->where(fn (Builder $w) => $w->whereNotNull('notification_id')
            ->orWhereIn('kind', QuietHours::WAITS)->orWhere('kind', 'LIKE', 'rule:%'));
    }

    public function waits(): bool
    {
        return ! $this->urgent && ($this->notification_id !== null || in_array(NotificationChannels::root($this->kind), QuietHours::WAITS, true));
    }

    /** في الصفّ وحان وقتُه: ما أُجّل إلى نهاية الهدوء ليس عالقاً */
    public function scopeDue(Builder $q): void
    {
        $q->where('state', 'queued');
        if (hub_has_col('outbox', 'held_until')) $q->where(fn (Builder $w) => $w->whereNull('held_until')->orWhere('held_until', '<=', now()));
    }

    /** ما في الصفّ لكلِّ قناة: ما حان وقتُه، وما أُجّل إلى نهاية الهدوء @return array<string, array{due: int, held: int}> */
    public static function queue(): array
    {
        $held = hub_has_col('outbox', 'held_until') ? DB::raw("SUM(CASE WHEN held_until > '" . now()->toDateTimeString() . "' THEN 1 ELSE 0 END) as h") : DB::raw('0 as h');
        $out = [];
        foreach (DB::table('outbox')->where('state', 'queued')->select('channel', DB::raw('COUNT(*) as c'), $held)->groupBy('channel')->orderBy('channel')->get() as $r) {
            $out[(string) $r->channel] = ['due' => (int) $r->c - (int) $r->h, 'held' => (int) $r->h];
        }

        return $out;
    }

    /** منذ متى ينتظر أقدمُ ما حان وقتُه؟ ما أُجّل يُعدُّ انتظارُه من الإفراج عنه لا من إنشائه */
    public static function oldestDue(): ?Carbon
    {
        $at = self::query()->due()->min(hub_has_col('outbox', 'held_until') ? DB::raw('COALESCE(held_until, created_at)') : 'created_at');

        return $at === null ? null : Carbon::parse($at);
    }

    /** لصاحبه وحدَه بطلبه: لا تسقط إلى القناة العامة إن أزال وجهتَه */
    public function isPersonal(): bool
    {
        return $this->notification_id !== null && ! in_array(NotificationChannels::root($this->kind), NotificationChannels::OWN_SENDER, true);
    }
}
