<?php

namespace App\Support\Reports\Schedule;

use App\Models\ReportSchedule;
use Carbon\CarbonImmutable;

/**
 * متى يحين دورُ تقريرٍ مجدول، وما اسمُ الدور. تشغيلان لهما الاسمُ نفسُه دورٌ واحد، فبه يُعرف المكرَّر.
 * الساعةُ ساعةُ المنشأة. والدورُ الذي فات والمجدولُ متوقّفٌ يُعوَّض ما دام ينفع: اليوميُّ حتى السادسة من صباح غده، والأسبوعيُّ
 * خمسةَ أيّام، والشهريُّ عشرين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Analytics/Support/Recurrence.php
 */
final class Recurrence
{
    public const DAILY = 'daily';
    public const WEEKLY = 'weekly';
    public const MONTHLY = 'monthly';
    public const ALL = [self::DAILY => 'كلَّ يوم', self::WEEKLY => 'كلَّ أسبوع', self::MONTHLY => 'كلَّ شهر'];

    /** آخرُ يومٍ في كلِّ الشهور */
    public const LAST_SAFE_DAY = 28;

    /** أيّامُ الأسبوع بترقيم ISO، من الأحد */
    public const DAYS = [7 => 'الأحد', 1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت'];

    private const LATE = [self::DAILY => 1, self::WEEKLY => 5, self::MONTHLY => 20];
    private const DAILY_UNTIL_HOUR = 6;

    /** @return array{slot: string, due: CarbonImmutable}|null الدورُ المستحقُّ الآن */
    public static function turn(ReportSchedule $s, CarbonImmutable $now): ?array
    {
        for ($back = 0; $back <= (self::LATE[$s->frequency] ?? 0); $back++) {
            $due = $now->subDays($back)->setTime($s->hour, 0);
            if (! self::falls($s, $due) || $due->greaterThan($now)) continue;
            if ($s->frequency === self::DAILY && $back > 0 && $now->hour >= self::DAILY_UNTIL_HOUR) return null;

            return $s->since !== null && $due->lessThan($s->since) ? null : ['slot' => self::slot($s->frequency, $due), 'due' => $due];
        }

        return null;
    }

    /** الموعدُ القادم بعد هذه اللحظة، وما أُنجز دورُه لا يعود */
    public static function next(ReportSchedule $s, CarbonImmutable $now): CarbonImmutable
    {
        for ($i = 0; $i < 63; $i++) {
            $due = $now->addDays($i)->setTime($s->hour, 0);
            if (self::falls($s, $due) && $due->greaterThan($now) && self::slot($s->frequency, $due) !== $s->last_slot) return $due;
        }

        throw new \LogicException('موعدٌ لا يأتي: ' . $s->frequency);
    }

    /** «كلَّ أسبوعٍ يوم الأحد الساعة 08:00» */
    public static function words(ReportSchedule $s): string
    {
        return (match ($s->frequency) {
            self::WEEKLY => 'كلَّ ' . (self::DAYS[$s->day] ?? '—'), self::MONTHLY => "يوم {$s->day} من كلِّ شهر", default => 'كلَّ يوم',
        }) . ' الساعة ' . sprintf('%02d:00', $s->hour);
    }

    private static function falls(ReportSchedule $s, CarbonImmutable $on): bool
    {
        return match ($s->frequency) {
            self::DAILY => true, self::WEEKLY => $on->isoWeekday() === $s->day, self::MONTHLY => $on->day === $s->day, default => false,
        };
    }

    private static function slot(string $frequency, CarbonImmutable $due): string
    {
        return $due->format(match ($frequency) { self::WEEKLY => 'o-\WW', self::MONTHLY => 'Y-m', default => 'Y-m-d' });
    }
}
