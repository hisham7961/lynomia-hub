<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Manifest\Reads;
use App\Support\Platform\Counted;
use Carbon\CarbonImmutable;

/**
 * متى يُقرأ نوعٌ بعد هذا، ومتى يُعدّ متأخّراً، وبأيّامِ من يُسأل عنه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Rhythm.php
 */
final class Rhythm
{
    /** لا شيءَ يُقرأ أقلَّ من مرّةٍ في الشهر */
    public const SELDOM = 44_640;

    /** إيقاعٌ بهذا القِصر يُقال عنه «يكاد يكون لحظتَه»، ولا يكون إلا لبيانٍ يسمّيه */
    public const NEAR_MINUTES = 15;

    /** المرّةُ التالية بعد لحظة. لكلِّ نوعٍ دقيقتُه في إيقاعه: مئةٌ تُقرأ كلَّ ساعةٍ لا تسأل كلُّها على رأسها */
    public static function next(ConnectStream $stream, CarbonImmutable $after): CarbonImmutable
    {
        $every = $stream->every_minutes * 60;
        $its = crc32('stream '.$stream->id) % $every;
        $turn = intdiv($after->getTimestamp() - $its, $every) + 1;

        return CarbonImmutable::createFromTimestampUTC($turn * $every + $its);
    }

    /** ثلاثُ قراءاتٍ لم تأتِ، ولا أقلَّ من ساعة */
    public static function lateAfterMinutes(ConnectStream $stream): int
    {
        return max(60, 3 * $stream->every_minutes);
    }

    public static function isLate(ConnectStream $stream, ?CarbonImmutable $to): bool
    {
        $since = $to ?? $stream->on_since;

        return $stream->is_on && $since !== null && $since->lessThan(CarbonImmutable::now()->subMinutes(self::lateAfterMinutes($stream)));
    }

    public static function zone(Reads $reads, ConnectSource $source): string
    {
        return $reads->zone === 'source' ? ($source->zone ?: 'UTC') : $reads->zone;
    }

    /** أوّلُ يومٍ يُطلب بعينه: من أسئلةٍ عدّةٍ ما زالت كلُّها تجيب عنه */
    public static function oldestToAsk(Reads $reads, ConnectSource $source): CarbonImmutable
    {
        return array_reduce(array_filter($reads->parts, self::goesByTime(...)), static fn (CarbonImmutable $oldest, Reads $part): CarbonImmutable => $oldest->max(self::oldest($part, $source)), self::oldest($reads, $source));
    }

    /** أوّلُ يومٍ ما زال المزوّدُ يعطيه */
    public static function oldest(Reads $reads, ConnectSource $source): CarbonImmutable
    {
        return CarbonImmutable::now()->setTimezone(self::zone($reads, $source))->startOfDay()->subDays($reads->daysBack);
    }

    /** منذ متى يُراد: اليومُ الذي اختاره شخص، ولا أقدمَ ممّا يبلغه المزوّد. فارغٌ حيث لا وقتَ في السؤال */
    public static function wantedFrom(ConnectStream $stream, Reads $reads, ConnectSource $source): ?CarbonImmutable
    {
        if (! self::goesByTime($reads)) return null;
        $oldest = self::oldest($reads, $source);
        $chosen = $stream->from_day === null ? null : self::day($stream->from_day, self::zone($reads, $source));

        return $chosen === null || $chosen->lessThan($oldest) ? $oldest : $chosen;
    }

    /** هل يُسأل عن مدّةٍ بعينها. وغيرُها يعطي كلَّ ما عنده، أو ما استجدّ منذ علامة */
    public static function goesByTime(Reads $reads): bool
    {
        return in_array($reads->by['kind'] ?? 'none', ['changed', 'day'], true);
    }

    /** أوّلُ لحظةٍ من يومٍ محفوظ، بساعة المكان الذي يُحسب به */
    public static function day(CarbonImmutable $day, string $zone): CarbonImmutable
    {
        return CarbonImmutable::parse($day->format('Y-m-d'), $zone);
    }

    /** «كل ساعة»، «كل 15 دقيقة»، «كل يومين» */
    public static function told(int $minutes): string
    {
        [$n, $what, $one] = match (true) {
            $minutes % 1_440 === 0 => [intdiv($minutes, 1_440), 'day', 'يوم'],
            $minutes % 60 === 0 => [intdiv($minutes, 60), 'hour', 'ساعة'],
            default => [$minutes, 'minute', 'دقيقة'],
        };

        return 'كل '.($n === 1 ? $one : Counted::after($n, $what));
    }
}
