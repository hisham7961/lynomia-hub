<?php

namespace App\Support\Platform;

/** **العددُ ومعدودُه:** «يوم واحد» و«يومين» و«5 أيّام» و«12 يوماً» — لا «5 يوماً» ولا «1 عميلاً» */
final class Counted
{
    /** المفرد · المثنّى (واليومُ منصوبٌ أو مجرورٌ أينما استُعمل) · جمعُ ٣–١٠ · تمييزُ ١١ فما فوق · المضافُ إليه بعد المئة */
    private const FORMS = [
        'day' => ['يوم واحد', 'يومين', 'أيّام', 'يوماً', 'يوم'],
        'customer' => ['عميل واحد', 'عميلان', 'عملاء', 'عميلاً', 'عميل'],
        'draft' => ['مسودة واحدة', 'مسودتان', 'مسودات', 'مسودة', 'مسودة'],
        'round' => ['جولة واحدة', 'جولتان', 'جولات', 'جولة', 'جولة'],
        'call' => ['نداء واحد', 'نداءان', 'نداءات', 'نداءً', 'نداء'],
        'item' => ['صنف واحد', 'صنفان', 'أصناف', 'صنفاً', 'صنف'],
    ];

    /** @param 'day'|'customer'|'item'|'draft'|'round'|'call' $what */
    public static function of(int $n, string $what): string
    {
        [$one, $two, $few, $many, $hundred] = self::FORMS[$what];
        $tail = $n % 100;

        return match (true) {
            $n === 1 => $one,
            $n === 2 => $two,
            $tail >= 3 && $tail <= 10 => $n . ' ' . $few,
            $tail >= 11 => $n . ' ' . $many,
            default => $n . ' ' . ($n === 0 ? $many : $hundred),
        };
    }
}
