<?php

namespace App\Support\Connect\Way;

use App\Support\Connect\Contracts\Refused;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * بأيِّ سرعةٍ يُسأل حسابٌ واحد. كلُّ عمليّةٍ تأخذ دورَها من الموضع نفسِه، فعشرٌ معاً ليست أسرعَ من واحدة. يُحفظ بمعرّف
 * الحساب وليس فيه إلا لحظاتٌ وأعداد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Pace.php
 */
final class Pace
{
    /** أطولَ من هذا لا ينتظر أحد: يعود العملُ ويأتي من جديد. */
    private const MOST_WAIT_MS = 5_000;

    /**
     * @param  array<string, mixed>  $limits
     * @throws Refused
     */
    public function take(string $account, array $limits): void
    {
        $now = self::now();
        $until = (int) Cache::get("connect:until:{$account}", 0);

        if ($until - $now > self::MOST_WAIT_MS) {
            throw new Refused(Refused::TOO_FAST, 'waits_for_the_provider', againAfter: intdiv($until - $now, 1_000) + 1);
        }

        try {
            $at = Cache::lock("connect:turn:{$account}", 5)->block(3, function () use ($account, $limits, $now, $until): int {
                $at = max($now, $until, (int) Cache::get("connect:next:{$account}", 0));

                // دورٌ لا ينتظره أحدٌ لا يؤخذ، وإلا دفعه من يعودون أبعدَ فأبعد.
                if ($at - $now > self::MOST_WAIT_MS) {
                    throw new Refused(Refused::TOO_FAST, 'too_many_at_once', againAfter: intdiv($at - $now, 1_000) + 1);
                }

                self::countTheDay($account, $limits['a_day'] ?? null);
                Cache::put("connect:next:{$account}", $at + (int) ($limits['every_ms'] ?? 0), 120);

                return $at;
            });
        } catch (LockTimeoutException) {
            throw new Refused(Refused::TOO_FAST, 'too_many_at_once', againAfter: 10);
        }

        if ($at > $now) {
            Sleep::usleep(($at - $now) * 1_000);
        }
    }

    /** واحدٌ آخرُ ممّا يسمح به اليوم، يُعدّ حيث يخرج السؤالُ وحده، تحت قفل الدور. */
    private static function countTheDay(string $account, ?int $aDay): void
    {
        if ($aDay === null) {
            return;
        }

        $day = self::day($account);
        $asked = (int) Cache::get($day, 0);

        if ($asked >= $aDay) {
            throw new Refused(Refused::TOO_FAST, 'day_used_up', againAfter: (int) now('UTC')->diffInSeconds(now('UTC')->endOfDay(), true) + 1);
        }

        Cache::put($day, $asked + 1, 172_800);
    }

    /** كم سؤالاً سُئل اليومَ حسابٌ له حدٌّ في اليوم. */
    public static function usedToday(string $account): int
    {
        return (int) Cache::get(self::day($account), 0);
    }

    private static function day(string $account): string
    {
        return 'connect:day:'.$account.':'.now('UTC')->format('Y-m-d');
    }

    /** قال المزوّدُ متى يُعاد. */
    public function hold(string $account, int $seconds): void
    {
        Cache::put("connect:until:{$account}", self::now() + $seconds * 1_000, $seconds + 1);
    }

    /**
     * ما يقوله المزوّدُ إنّه بقي. وحيث لا يبقى شيءٌ ينتظر السؤالُ التالي قبل أن يُسأل لا بعد أن يُرفض.
     *
     * @param  array<string, mixed>  $limits
     */
    public function hear(string $account, array $limits, Raw $raw): void
    {
        $left = $limits['left'] ?? null;
        $said = is_array($left) ? $raw->header($left['header']) : null;

        if (! is_array($left) || $said === null) {
            return;
        }

        $isOut = $left['as'] === 'left'
            ? preg_match('/^\d+/', $said, $met) === 1 && (int) $met[0] < 1
            : preg_match('~^(\d+)\s*/\s*(\d+)$~D', trim($said), $met) === 1 && (int) $met[1] >= (int) $met[2] - 1;

        if (! $isOut) {
            return;
        }

        $resets = $raw->header($left['resets'] ?? null);
        $seconds = $resets !== null && preg_match('/^\d{1,10}/', $resets, $met) === 1 ? ((int) $met[0]) - (($left['resets_as'] ?? 'seconds') === 'unix' ? now()->getTimestamp() : 0) : 2;

        if ($seconds > 0) {
            $this->hold($account, min($seconds, Judged::LONGEST_WAIT));
        }
    }

    private static function now(): int
    {
        return (int) now()->getTimestampMs();
    }
}
