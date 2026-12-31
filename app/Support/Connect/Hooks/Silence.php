<?php

namespace App\Support\Connect\Hooks;

use App\Casts\Moment;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Life\HookDesk;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * **عنوانٌ سكت**: لم يطرقه أحدٌ ساعات، بينما وجدت قراءةٌ في موعدها ما هو أحدثُ من آخر رسالة. وما سكت لأنّ شيئاً لم يحدث
 * ليس منها. يُحسب حين يُسأل ولا يُكتب، فيزول وحدَه حين تأتي رسالة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Hooks/HookClock.php (listen)
 */
final readonly class Silence
{
    public const HOURS = 6;

    public function __construct(private HookDesk $desk) {}

    /**
     * @param  Collection<int, ConnectHook>  $hooks
     * @return array<int, array{since: CarbonImmutable, dataset: string}> منذ متى، وفيمَ ظهر، برقم العنوان
     */
    public function among(Collection $hooks): array
    {
        $before = now()->subHours(self::HOURS)->toImmutable();
        $quiet = [];

        foreach ($hooks as $hook) {
            if ($hook->state !== ConnectHook::OPEN || $hook->opened_at === null || $hook->opened_at->greaterThan($before)) continue;
            $last = max($hook->lastAt(), self::turnedAwayAt($hook));
            $since = $last === null || $last->lessThan($hook->opened_at) ? $hook->opened_at : $last;
            if ($since->greaterThan($before)) continue;
            $source = ConnectSource::query()->find($hook->connect_source_id);
            $told = $source === null || $source->state !== ConnectSource::GIVEN ? null : $this->desk->messagesOf($source);
            if ($source === null || $told === null) continue;

            // قراءةٌ تبدأ ممّا بعد آخر رسالة: ما جاءت به جديداً كان على رسالةٍ أن تقوله
            $streams = ConnectStream::query()->where('connect_source_id', $source->id)->where(static fn ($its) => $its->whereIn('dataset', array_column($told->means, 'dataset')))->pluck('dataset', 'id');
            $run = ConnectRun::query()->where('connect_source_id', $source->id)->where(static fn ($its) => $its->whereIn('connect_stream_id', $streams->keys()))->where('mode', Taking::INCREMENTAL)->where('state', ConnectRun::WHOLE)
                ->where('since_at', '>=', Moment::of($since))->where(static fn ($its) => $its->where('rows_fresh', '>', 0)->orWhere('rows_changed', '>', 0))->orderByDesc('id')->value('connect_stream_id');
            if ($run !== null) $quiet[$hook->id] = ['since' => $since, 'dataset' => (string) $streams[$run]];
        }

        return $quiet;
    }

    /** آخرُ رسالةٍ صحيحةٍ رددناها لأنّ القراءةَ كانت مطفأة: طرق، فلا يُقال إنّه سكت */
    private static function turnedAwayAt(ConnectHook $hook): ?CarbonImmutable
    {
        $last = ConnectHookRefusal::where('connect_hook_id', $hook->id)->where('why', ConnectHookRefusal::TURNED_OFF)->max('last_at');

        return $last === null ? null : CarbonImmutable::parse($last, config('app.timezone'));
    }
}
