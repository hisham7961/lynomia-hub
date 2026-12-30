<?php

namespace App\Support\Metrics\Planning;

/**
 * متى يقع رمضان في شهرٍ ميلاديّ، بحساب أمّ القرى. وقد يختلف عن الرؤية يوماً.
 *
 * التوقعُ لا يعالج انتقالَ رمضان (والأصلُ لا يعالجه): الموسمُ عنده شهورُ السنة الشمسية. فهنا يُقال متى يختلف الشهرُ المتوقَّع عن
 * مثله في العام الماضي بأيّام رمضان، ليُقرأ الرقمُ بحذر. ولا يُعدَّل به رقم.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Seasons/Seasons.php
 */
final class Ramadan
{
    /** فرقٌ أقلُّ من هذا لا يُقال */
    private const DAYS = 5;

    /** أيّامُ رمضان في شهرٍ «2026-02»، أو null حيث لا امتدادَ intl */
    public static function daysIn(string $month): ?int
    {
        $c = class_exists(\IntlCalendar::class) ? \IntlCalendar::createInstance('UTC', 'en@calendar=islamic-umalqura') : null;
        if ($c === null) return null;
        $n = 0;
        for ($d = 1, $last = History::daysIn($month); $d <= $last; $d++) {
            $c->setTime(((float) gmmktime(12, 0, 0, (int) substr($month, 5, 2), $d, (int) substr($month, 0, 4))) * 1000);
            if ($c->get(\IntlCalendar::FIELD_MONTH) === 8) $n++;   // الأشهرُ من الصفر: رمضانُ ثامنُها
        }

        return $n;
    }

    /** @param list<string> $months الشهورُ المتوقَّعة */
    public static function note(array $months): ?string
    {
        $say = [];
        foreach ($months as $m) {
            [$now, $was] = [self::daysIn($m), self::daysIn(History::shift($m, -12))];
            if ($now === null || $was === null || abs($now - $was) < self::DAYS) continue;
            $say[] = "{$m} فيه {$now} من أيّام رمضان وكان في مثله قبل سنة {$was}";
        }

        return $say === [] ? null : 'رمضانُ ينتقل، والتوقعُ لا يعالج ذلك: ' . implode('، و', $say) . '. فاقرأ توقعَ ' . (count($say) === 1 ? 'هذا الشهر' : 'هذه الشهور') . ' بحذر.';
    }
}
