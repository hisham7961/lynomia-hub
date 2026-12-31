<?php

namespace App\Support\Connect\Files\Written;

use DateTimeImmutable;
use DateTimeZone;

/**
 * كيف يكتب الجدولُ أيّامَه، وما هو كلٌّ منها.
 *
 * `03/04/2027` في أبريل أو في مارس. ويومٌ واحدٌ في العمود لا شهرَ ثالثَ عشرَ له يحسمه لكلِّها؛ وحيث لا يحسمه شيءٌ يُسأل من
 * عنده الملفّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Written/WrittenDays.php
 */
final class WrittenDays
{
    /** `2027-01-31`، `2027/01/31`، `20270131` */
    public const YEAR_FIRST = 'ymd';

    /** `31/01/2027`، `31.01.2027`، `31-01-27` */
    public const DAY_FIRST = 'dmy';

    /** `01/31/2027` */
    public const MONTH_FIRST = 'mdy';

    /** `31 Jan 2027`، `Jan 31, 2027`، `31 يناير 2027` */
    public const MONTH_BY_NAME = 'named';

    /** `27-01-31`: وقد تكون السابعَ والعشرين من يناير 2031، فيُسأل عنها */
    public const SHORT_YEAR_FIRST = 'yymd';

    /** `27-Jan-05`. ولا يُسأل عنها إلا حيث تبدو قراءتُها المألوفةُ بعيدة: `05-Jan-27` تكتبها بنوكٌ كثيرة */
    public const SHORT_YEAR_BY_NAME = 'yynamed';

    public const ALL = [self::YEAR_FIRST, self::DAY_FIRST, self::MONTH_FIRST, self::MONTH_BY_NAME, self::SHORT_YEAR_FIRST, self::SHORT_YEAR_BY_NAME];

    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9, 'sept' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        'يناير' => 1, 'فبراير' => 2, 'مارس' => 3, 'ابريل' => 4, 'مايو' => 5, 'يونيو' => 6, 'يوليو' => 7, 'اغسطس' => 8, 'سبتمبر' => 9, 'اكتوبر' => 10, 'نوفمبر' => 11, 'ديسمبر' => 12,
        'كانون الثاني' => 1, 'شباط' => 2, 'اذار' => 3, 'نيسان' => 4, 'ايار' => 5, 'حزيران' => 6, 'تموز' => 7, 'اب' => 8, 'ايلول' => 9, 'تشرين الاول' => 10, 'تشرين الثاني' => 11, 'كانون الاول' => 12,
    ];

    private const TIME = '(?:[T ]+(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?\s*(AM|PM|am|pm|ص|م)?\s*(Z|UTC|GMT|[+-]\d{2}:?\d{2})?)?';

    /** اليومُ وحدَه أيّاً كان الوقتُ بعده */
    public static function read(string $said, string $style): ?string
    {
        return self::parts($said, $style)[0] ?? null;
    }

    /**
     * اليومُ كما كُتب، إلا لحظةً تُعرف منطقتُها، بجانبها أو لأنّ شخصاً قال إنّ للجدول ساعةً أخرى: يومُها بمنطقة المصدر، كما يضعها
     * قارئُ الأنظمة ({@see \App\Support\Connect\Reading\Words}). ومنتصفُ الليل يومٌ بلا وقت.
     *
     * @param  ?string  $clock  ساعةُ الجدول حيث قيلت
     */
    public static function dayIn(string $said, string $style, string $zone, ?string $clock = null): ?string
    {
        $parts = self::parts($said, $style);

        $isADay = $parts === null || ($parts[2] === null && (($clock ?? $zone) === $zone || $parts[1] === '00:00:00'));

        return $isADay ? $parts[0] ?? null : self::moment($said, $style, $clock ?? $zone)?->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
    }

    /** لحظةٌ بالمنطقة التي قيلت بها، وإلا بالتي قيلت للجدول. ويومٌ وحدَه أوّلُه */
    public static function moment(string $said, string $style, string $zone): ?DateTimeImmutable
    {
        $parts = self::parts($said, $style);
        if ($parts === null) return null;

        [$day, $time, $offset] = $parts;
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$day} {$time}", new DateTimeZone($offset ?? $zone));

        return $moment === false ? null : $moment;
    }

    /**
     * @param  iterable<string>  $said
     * @return array{fits: list<string>, asks: bool}
     */
    public static function waysOf(iterable $said): array
    {
        $ways = self::ways();
        foreach ($said as $one) $ways->hear($one);

        return $ways->told();
    }

    public static function ways(): WaysOf
    {
        return new WaysOf(self::ALL, self::read(...), [self::SHORT_YEAR_BY_NAME => self::MONTH_BY_NAME]);
    }

    /** @return ?array{string, string, ?string} اليوم، ووقتُه، وبُعدُه عن غرينتش */
    private static function parts(string $said, string $style): ?array
    {
        // يومٌ وحدَه كما في أكثر الجداول
        if ($style === self::YEAR_FIRST && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $said, $m) === 1) {
            return $m[1] >= '1970' && $m[1] <= '2200' && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? [$said, '00:00:00', null] : null;
        }

        $said = (string) preg_replace('/^(\d{4})(\d{2})(\d{2})(?=$|[T ])/', '$1-$2-$3', Digits::of($said));
        $read = match ($style) {
            self::YEAR_FIRST => preg_match('#^(\d{4})([-/.])(\d{1,2})\2(\d{1,2})' . self::TIME . '$#uD', $said, $m) === 1 ? [$m[1], $m[3], $m[4], array_slice($m, 5)] : null,
            self::DAY_FIRST => preg_match('#^(\d{1,2})([-/.])(\d{1,2})\2(\d{4}|\d{2})' . self::TIME . '$#uD', $said, $m) === 1 ? [$m[4], $m[3], $m[1], array_slice($m, 5)] : null,
            self::MONTH_FIRST => preg_match('#^(\d{1,2})([-/.])(\d{1,2})\2(\d{4}|\d{2})' . self::TIME . '$#uD', $said, $m) === 1 ? [$m[4], $m[1], $m[3], array_slice($m, 5)] : null,
            self::SHORT_YEAR_FIRST => preg_match('#^(\d{2})([-/.])(\d{1,2})\2(\d{1,2})' . self::TIME . '$#uD', $said, $m) === 1 ? [$m[1], $m[3], $m[4], array_slice($m, 5)] : null,
            self::MONTH_BY_NAME => self::named($said),
            self::SHORT_YEAR_BY_NAME => self::named($said, isYearFirst: true),
            default => null,
        };
        if ($read === null) return null;

        [$year, $month, $day, $time] = $read;
        $year = strlen((string) $year) === 2 ? 2000 + (int) $year : (int) $year;
        if ($year < 1970 || $year > 2200 || ! checkdate((int) $month, (int) $day, $year)) return null;

        $hour = (int) ($time[0] ?? 0);
        $half = strtolower($time[3] ?? '');
        if ($half !== '') {
            if ($hour < 1 || $hour > 12) return null;
            $hour = $hour % 12 + (in_array($half, ['pm', 'م'], true) ? 12 : 0);
        }
        if ($hour > 23 || (int) ($time[1] ?? 0) > 59 || (int) ($time[2] ?? 0) > 59) return null;
        $offset = $time[4] ?? '';

        return [sprintf('%04d-%02d-%02d', $year, $month, $day), sprintf('%02d:%02d:%02d', $hour, (int) ($time[1] ?? 0), (int) ($time[2] ?? 0)), $offset === '' ? null : (in_array($offset, ['Z', 'UTC', 'GMT'], true) ? 'UTC' : $offset)];
    }

    /** @return ?array{string, int, string, array<int, string>} */
    private static function named(string $said, bool $isYearFirst = false): ?array
    {
        if ($isYearFirst) {
            if (preg_match('#^(\d{2})[-/ .]+(\p{L}[\p{L} ]*?)\.?[-/ .,،]+(\d{1,2})' . self::TIME . '$#uD', $said, $m) !== 1) return null;
            [$year, $name, $day, $time] = [$m[1], $m[2], $m[3], array_slice($m, 4)];
        } elseif (preg_match('#^(\d{1,2})[-/ .]+(\p{L}[\p{L} ]*?)\.?[-/ .,،]+(\d{4}|\d{2})' . self::TIME . '$#uD', $said, $m) === 1) {
            [$day, $name, $year, $time] = [$m[1], $m[2], $m[3], array_slice($m, 4)];
        } elseif (preg_match('#^(\p{L}+)\.? (\d{1,2}),? (\d{4})' . self::TIME . '$#uD', $said, $m) === 1) {
            [$day, $name, $year, $time] = [$m[2], $m[1], $m[3], array_slice($m, 4)];
        } else {
            return null;
        }
        $month = self::MONTHS[str_replace(['أ', 'إ', 'آ'], 'ا', mb_strtolower(trim($name)))] ?? null;

        return $month === null ? null : [$year, $month, $day, $time];
    }
}
