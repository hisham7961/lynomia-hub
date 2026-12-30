<?php

namespace App\Support\Metrics\Commerce;

/** حدودُ هذا المجلّد من إعدادات المنشأة. القيمةُ المكتوبةُ خطأً تعود إلى الافتراض، والشاشةُ تعرض ما استُعمل فعلاً. */
final class CommerceSettings
{
    /** أربعةُ حدودٍ صاعدةٌ لكلٍّ: حداثةٌ بالأيّام، وعددُ أوامر، ومبالغُ بعملة Hub الأساس @return array{days: list<string>, orders: list<string>, amounts: list<string>} */
    public static function rfm(): array
    {
        return ['days' => self::cuts((string) setting('commerce.rfm_days', '30,60,120,240'), '30,60,120,240'),
            'orders' => self::cuts((string) setting('commerce.rfm_orders', '1,2,4,8'), '1,2,4,8'),
            'amounts' => self::cuts((string) setting('commerce.rfm_amounts', '1000,5000,20000,50000'), '1000,5000,20000,50000')];
    }

    /** @return list<string> */
    private static function cuts(string $written, string $default): array
    {
        $cuts = array_map('trim', explode(',', strtr($written, ['،' => ',', ';' => ','])));
        $ok = count($cuts) === 4;
        foreach ($cuts as $i => $c) $ok = $ok && preg_match('/^\d{1,12}$/', $c) === 1 && ($i === 0 || (int) $c > (int) $cuts[$i - 1]);

        return $ok ? array_values($cuts) : explode(',', $default);
    }

    /** حصّةُ الفئة أ ثم ب من المساهمة، بالمئة @return array{0: int, 1: int} */
    public static function abc(): array
    {
        $a = self::whole(setting('commerce.abc_a', '80'), 80, 1, 99);

        return [$a, self::whole(setting('commerce.abc_b', '15'), 15, 0, 100 - $a)];
    }

    /** مهلةُ التوريد المُدخَلة لمن لا تكفي أوامرُ شرائه. null = لم تُدخَل، فلا كميّةَ تُقترح */
    public static function leadDays(): ?int
    {
        $v = trim((string) setting('commerce.lead_days', ''));

        return preg_match('/^\d{1,3}$/', $v) === 1 && (int) $v > 0 ? (int) $v : null;
    }

    public static function safetyDays(): int
    {
        return self::whole(setting('commerce.safety_days', '7'), 7, 0, 180);
    }

    public static function orderDays(): int
    {
        return self::whole(setting('commerce.order_days', '30'), 30, 1, 365);
    }

    /** ما ليس عدداً يعود إلى الافتراض المعلن لا إلى الصفر؛ والعددُ خارجَ المدى يُردّ إلى طرفه */
    private static function whole(mixed $written, int $default, int $min, int $max): int
    {
        $v = strtr(trim((string) $written), array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)));

        return max($min, min($max, preg_match('/^\d{1,6}$/', $v) === 1 ? (int) $v : $default));
    }
}
