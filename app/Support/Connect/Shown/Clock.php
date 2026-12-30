<?php

namespace App\Support\Connect\Shown;

use App\Support\Platform\BusinessDate;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/** لحظةٌ كما تُكتب على شاشة: بساعة المنشأة، ومن اليسار إلى اليمين داخل نصٍّ عربيّ */
final class Clock
{
    public static function at(?DateTimeInterface $moment, string $else = 'لم يحدث بعد'): HtmlString
    {
        return self::bare($moment === null ? null : Carbon::instance($moment)->setTimezone(BusinessDate::tz())->format('Y-m-d H:i'), $else);
    }

    /** يومُ لحظةٍ بساعة المنشأة: حيث لا تلزم الساعة */
    public static function on(?DateTimeInterface $moment, string $else = 'غير محدد'): HtmlString
    {
        return self::bare($moment === null ? null : Carbon::instance($moment)->setTimezone(BusinessDate::tz())->format('Y-m-d'), $else);
    }

    /** لحظةٌ بساعة مصدرها كما جاءت */
    public static function there(?DateTimeInterface $moment, string $else = 'لا شيء بعد'): HtmlString
    {
        return self::bare($moment?->format('Y-m-d H:i'), $else);
    }

    /** يومٌ من تقويمٍ لا يُنقل بين المناطق */
    public static function day(?DateTimeInterface $day, string $else = 'غير محدد'): HtmlString
    {
        return self::bare($day?->format('Y-m-d'), $else);
    }

    private static function bare(?string $told, string $else): HtmlString
    {
        return new HtmlString($told === null ? e($else) : '<bdi dir="ltr">'.$told.'</bdi>');
    }
}
