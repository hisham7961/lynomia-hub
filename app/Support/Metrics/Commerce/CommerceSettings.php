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
        $a = max(1, min(99, (int) setting('commerce.abc_a', '80')));

        return [$a, max(0, min(100 - $a, (int) setting('commerce.abc_b', '15')))];
    }

    /** مهلةُ التوريد المُدخَلة لمن لا تكفي أوامرُ شرائه. null = لم تُدخَل، فلا كميّةَ تُقترح */
    public static function leadDays(): ?int
    {
        $v = trim((string) setting('commerce.lead_days', ''));

        return preg_match('/^\d{1,3}$/', $v) === 1 && (int) $v > 0 ? (int) $v : null;
    }

    public static function safetyDays(): int
    {
        return max(0, min(180, (int) setting('commerce.safety_days', '7')));
    }

    public static function orderDays(): int
    {
        return max(1, min(365, (int) setting('commerce.order_days', '30')));
    }
}
