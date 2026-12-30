<?php

namespace App\Support\Connect\Shown;

use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Hooks\Silence;
use App\Support\Connect\Life\HookDesk;
use App\Support\Connect\Manifest\Messages;
use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Words;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Collection;

/**
 * رسائلُ مصدر: عنوانُها وحالُه، وما رُدّ عند بابه، وما صار من آخرها. ولا يُعرض ما كان في رسالة: لا يُحفظ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Hub/{DoorsController,MessagesController}.php
 */
final readonly class MessagesPart
{
    public const LAST = 10;

    /** كم يوماً يُعدّ ما رُدّ عند الباب */
    public const REFUSED_DAYS = 7;

    public function __construct(private HookDesk $desk, private Silence $silence) {}

    /** @return array<string, mixed>|null لا شيءَ حيث لا يرسل المزوّدُ رسائل */
    public function of(ConnectSource $source, bool $mayManage): ?array
    {
        // والثاني: نسخةٌ لم تُرحَّل قاعدتُها بعد
        if ($source->state !== ConnectSource::GIVEN || ! SchemaCache::hasTable('connect_hooks')) return null;
        $told = $this->desk->messagesOf($source);
        $hook = ConnectHook::firstWhere('live_source', $source->id);
        $all = ConnectDelivery::where('connect_source_id', $source->id);
        $last = $all->clone()->latest('received_at')->latest('id')->limit(self::LAST)->get();
        // ما ينتظر شخصاً يظهر مهما كان قديماً
        $aside = $all->clone()->where('state', ConnectDelivery::SET_ASIDE)->latest('received_at')->latest('id')->limit(self::LAST)->get();
        $last = $aside->concat($last)->unique('id')->sortByDesc('id')->values();
        if ($told === null && $hook === null && $last->isEmpty()) return null;
        $people = People::of([$hook?->made_by, ...$last->pluck('again_by')->all()]);

        return [
            'how' => $told?->how['ar'], 'is_ours' => $told?->secret === Messages::OURS, 'tells' => $told === null ? [] : array_map(Words::dataset(...), array_values(array_unique(array_column($told->means, 'dataset')))),
            'may_make' => $mayManage && $told !== null && $hook === null, 'door' => $hook === null ? null : $this->door($hook, $people, $mayManage, $told !== null),
            'waiting' => $all->clone()->where(static fn ($its) => $its->whereIn('state', ConnectDelivery::LIVE))->count(),
            'last' => array_values($last->map(static fn (ConnectDelivery $one): array => self::message($one, $people, $mayManage))->all()),
        ];
    }

    /**
     * @param  array<string, string>  $people
     * @return array<string, mixed>
     */
    private function door(ConnectHook $hook, array $people, bool $mayManage, bool $isTold): array
    {
        $quiet = $this->silence->among(new Collection([$hook]))[$hook->id] ?? null;

        return [
            'id' => $hook->id, 'seen' => $hook->lock_version, 'code' => $hook->state, 'state' => Said::of('door', $hook->state), 'tone' => Tone::ofDoor($hook->state), 'ends_with' => $hook->ends_with,
            'made_by' => $people[$hook->made_by] ?? null, 'made_at' => $hook->created_at, 'secret_at' => $hook->secret_at, 'before_until' => $hook->before_until?->isFuture() === true ? $hook->before_until : null, 'last_at' => $hook->lastAt(),
            'quiet' => $quiet === null ? null : ['since' => $quiet['since'], 'dataset' => Words::dataset($quiet['dataset'])],
            'refused' => self::refused($hook),
            'may' => ! $mayManage ? [] : array_keys(array_filter(['secret' => $isTold, 'pause' => $hook->state === ConnectHook::OPEN, 'open' => $hook->state === ConnectHook::PAUSED, 'close' => true])),
        ];
    }

    /** @return list<array<string, mixed>> ما رُدّ عند بابه، سببٌ سبب، وآخرُ مرّةٍ لكلٍّ منها */
    private static function refused(ConnectHook $hook): array
    {
        $days = ConnectHookRefusal::where('connect_hook_id', $hook->id)->where('on_day', '>', now('UTC')->subDays(self::REFUSED_DAYS)->toDateString())->latest('last_at')->latest('id')->get();

        return array_values($days->groupBy('why')->map(static function (Collection $those, string $why): array {
            $last = $those->first();

            return ['why' => Said::why($why), 'times' => (int) $those->sum('times'), 'last_at' => $last?->last_at, 'off_by' => $why === ConnectHookRefusal::MOMENT_OFF ? self::apart((int) $last?->off_by) : null];
        })->all());
    }

    /**
     * @param  array<string, string>  $people
     * @return array<string, mixed>
     */
    private static function message(ConnectDelivery $one, array $people, bool $mayManage): array
    {
        $came = [];
        foreach ((array) $one->came as $what => $many) if ((int) $many > 0) $came[] = Said::of('came', (string) $what);

        return [
            'id' => $one->id, 'kind' => $one->kind, 'dataset' => $one->dataset === null ? null : Words::dataset($one->dataset), 'key' => $one->key, 'at' => $one->received_at, 'times' => $one->times,
            'state' => Said::of('message', $one->state), 'tone' => Tone::ofMessage($one->state), 'came' => $came, 'why' => $one->why === null ? null : Said::why($one->why, $one->detail),
            'due_at' => in_array($one->state, [ConnectDelivery::WAITING, ConnectDelivery::HELD_BACK], true) && $one->due_at?->isFuture() === true ? $one->due_at : null,
            'again_by' => $people[(string) $one->again_by] ?? null, 'may_again' => $mayManage && $one->state === ConnectDelivery::SET_ASIDE && $one->key !== null,
        ];
    }

    /** بكم يبعد الوقتُ الذي ذكرته عن وقتنا */
    private static function apart(int $seconds): string
    {
        $far = abs($seconds);
        [$many, $what] = match (true) {
            $far < 7_200 => [max(1, intdiv($far, 60)), 'minute'],
            $far < 172_800 => [intdiv($far, 3_600), 'hour'],
            default => [intdiv($far, 86_400), 'day'],
        };

        return Counted::of($many, $what).($seconds < 0 ? ' قبل وقتنا' : ' بعد وقتنا');
    }
}
