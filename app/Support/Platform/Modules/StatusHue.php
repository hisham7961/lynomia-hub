<?php

namespace App\Support\Platform\Modules;

/** لونُ محطة الحالة على السكة: يفرّق «جديد» و«قيد التنفيذ» و«ينتظر قراراً» حيث تجمعها hub_tone في «تنبيه» */
class StatusHue
{
    private const WORDS = [
        'violet' => ['انتظار', 'معلق', 'معلّق', 'مراجعة', 'اعتماد'],
        'sky' => ['جديد', 'مسود', 'مخطط', 'مجدول'],
        'aqua' => ['قيد', 'تنفيذ', 'جار', 'تجريب'],
    ];

    public static function of(?string $status): string
    {
        foreach (self::WORDS as $hue => $words) {
            foreach ($words as $w) {
                if (str_contains((string) $status, $w)) return $hue;
            }
        }

        return ['ok' => 'teal', 'bad' => 'coral', 'wn' => 'amber'][hub_tone((string) $status)] ?? 'graphite';
    }
}
