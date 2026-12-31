<?php

namespace App\Support\Connect\Hooks;

use App\Casts\Moment;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use Carbon\CarbonImmutable;

/**
 * ما لم يعد يلزم من الرسائل: كلامُها أوّلاً، ثمّ أنّها جاءت.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Hooks/HookClock.php (clear)
 */
final class Clearing
{
    public const KEEP_DAYS = 120;

    private const LEAST_DAYS = 14;

    private const AT_ONCE = 2_000;

    /** @return array{connect_deliveries: int, connect_hook_refusals: int} كم صفاً حُذف */
    public static function work(int $days): array
    {
        $now = CarbonImmutable::now();
        self::words($now->subDays(MessageWork::KEEP_WORDS_DAYS));
        $before = $now->subDays(max(self::LEAST_DAYS, $days));

        // آخرُ رسالةٍ لعنوانٍ قائمٍ تبقى: بها يُعرف منذ متى لم يطرقه أحد
        $last = ConnectDelivery::whereIn('connect_hook_id', ConnectHook::where('state', '<>', ConnectHook::CLOSED)->pluck('id')->all())->groupBy('connect_hook_id')->selectRaw('max(id) as id')->pluck('id')->all();
        $gone = 0;
        do {
            $those = ConnectDelivery::whereNotIn('state', ConnectDelivery::LIVE)->whereNotIn('id', $last)->where('received_at', '<', Moment::of($before))->limit(self::AT_ONCE)->delete();
            $gone += $those;
        } while ($those >= self::AT_ONCE);

        return ['connect_deliveries' => $gone, 'connect_hook_refusals' => ConnectHookRefusal::where('on_day', '<', $before->utc()->toDateString())->delete()];
    }

    /** ما لم يأتِ دورُه طوال هذه المدّة، ولو كانت القدرةُ مطفأةً فلا يعمل به أحد، وما وُضع جانباً ومعه كلامُه */
    private static function words(CarbonImmutable $before): void
    {
        ConnectDelivery::where('received_at', '<', Moment::of($before))
            ->where(static fn ($its) => $its->whereIn('state', ConnectDelivery::LIVE)->orWhere(static fn ($its) => $its->where('state', ConnectDelivery::SET_ASIDE)->whereNotNull('sealed')))
            ->update(['state' => ConnectDelivery::DROPPED, 'why' => 'waited_too_long', 'detail' => null, 'sealed' => null, 'lease' => null, 'lease_until' => null, 'worked_at' => now()]);
    }
}
