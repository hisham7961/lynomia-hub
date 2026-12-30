<?php

namespace App\Support\Metrics\Commerce;

/** حدودُ هذا المجلّد من إعدادات المنشأة. القيمةُ المكتوبةُ خطأً تعود إلى الافتراض، والشاشةُ تعرض ما استُعمل فعلاً. */
final class Settings
{
    /** حداثةٌ بالأيّام، وعددُ أوامر، ومبالغُ بعملة Hub الأساس: أربعةُ حدودٍ صاعدةٌ لكلٍّ */
    public const RFM = ['commerce.rfm_days' => '30,60,120,240', 'commerce.rfm_orders' => '1,2,4,8', 'commerce.rfm_amounts' => '1000,5000,20000,50000'];

    /** @return list<string> */
    public static function cuts(string $key): array
    {
        $read = fn (string $v) => array_map('trim', explode(',', strtr($v, ['،' => ',', ';' => ','])));
        $cuts = $read((string) setting($key, self::RFM[$key]));
        $ok = count($cuts) === 4;
        foreach ($cuts as $i => $c) $ok = $ok && preg_match('/^\d{1,12}$/', $c) === 1 && ($i === 0 || (int) $c > (int) $cuts[$i - 1]);

        return $ok ? array_values($cuts) : $read(self::RFM[$key]);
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
