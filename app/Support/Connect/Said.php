<?php

namespace App\Support\Connect;

use App\Support\Fabric\Datasets\Words;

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

    /** لماذا تقف قراءةٌ أو تنقص، أو رُدّ صفّ. والأدقُّ من السببين يتكلّم إن كانت له جملة */
    public static function why(?string $code, ?string $detail = null): string
    {
        if ($code === null) return '';
        $all = self::all();
        foreach ([$detail, $code] as $one) {
            if ($one === null) continue;
            $said = $all['why'][$one] ?? $all['problems'][$one] ?? Words::refused($one);
            if ($said !== $one) return $said;
        }

        return $all['why']['other'];
    }

    /** كلمةٌ قالها المزوّدُ ولا يعرفها الموصل، كما تأتي مع القراءة: «state:HELD» تصير «الحالة: HELD» */
    public static function theirWord(string $told): string
    {
        [$field, $its] = explode(':', $told, 2) + [1 => ''];

        return $its === '' ? $told : Words::field($field).': '.($its === 'other' ? 'كلمة أخرى' : $its);
    }

    /** موضعٌ من صفٍّ كما يسمّيه البيان: `country`، و`order_lines` لقائمةٍ فيه، و`order_lines.sku` لما فيها، و`keep_if.…` لما يُعرف به أيُّها يؤخذ */
    public static function place(string $told): string
    {
        [$of, $its] = explode('.', $told, 2) + [1 => ''];
        $list = Words::dataset($of);

        return match (true) {
            $of === 'keep_if' => 'ما يُعرف به أي الصفوف تؤخذ',
            $list === $of => Words::field($told),
            default => $its === '' ? $list : "{$list}: ".Words::field($its),
        };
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
