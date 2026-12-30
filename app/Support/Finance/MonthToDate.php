<?php

namespace App\Support\Finance;

use Illuminate\Support\Carbon;

/**
 * **الأيامُ نفسُها من شهرٍ سابق:** شهرٌ جارٍ لم يكتمل لا يُقارَن بشهرٍ كامل، وإلا ظهر هبوطٌ كاذبٌ
 * كلَّ أولِ شهر. ويُقصّ عند نهاية الشهر الأقصر (٣١ مارس يقابل فبراير كلَّه).
 */
final class MonthToDate
{
    /** @return array{0: string, 1: string} من أول الشهر إلى اليوم نفسِه منه */
    public static function range(int $monthsBack = 0, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy();
        $first = $today->copy()->startOfMonth()->subMonthsNoOverflow($monthsBack);

        return [$first->toDateString(),
            // بآخر اليوم: SQLite تخزّن التاريخَ بوقته، فالحدُّ بلا وقتٍ كان يُسقط يومَه
            $first->copy()->day(min($today->day, $first->daysInMonth))->toDateString() . ' 23:59:59'];
    }
}
