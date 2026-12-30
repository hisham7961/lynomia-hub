<?php

namespace App\Support\Connect;

/** الجملُ العربيّةُ لرموز المحرّك، من `resources/data/connect_words.php`. للشاشات والرسائل كلِّها، فلا يُقال الشيءُ بجملتين. */
final class Said
{
    /** @var array<string, array<string, string>>|null */
    private static ?array $all = null;

    /** كلمةٌ من مجموعة: `account`، `source`، `proof`… وما لا جملةَ له يعود رمزُه */
    public static function of(string $group, ?string $code): string
    {
        return $code === null ? '' : self::all()[$group][$code] ?? $code;
    }

    /** ما منع خطوة. وما بعد النقطتين اسمُ الحقل، فيُسأل عنه بـ{@see self::field()} */
    public static function problem(string $code): string
    {
        return self::of('problems', explode(':', $code, 2)[0]);
    }

    /** الحقلُ الذي يخصّه المنع، أو null */
    public static function field(string $code): ?string
    {
        return explode(':', $code, 2)[1] ?? null;
    }

    /** لماذا تقف قراءةٌ أو تنقص */
    public static function why(?string $code): string
    {
        if ($code === null) return '';
        $all = self::all();

        return $all['why'][$code] ?? $all['problems'][$code] ?? $all['why']['other'];
    }

    public static function has(string $group, string $code): bool
    {
        return isset(self::all()[$group][$code]);
    }

    /** @return array<string, array<string, string>> */
    public static function all(): array
    {
        return self::$all ??= require resource_path('data/connect_words.php');
    }
}
