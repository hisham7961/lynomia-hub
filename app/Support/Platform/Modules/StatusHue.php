<?php

namespace App\Support\Platform\Modules;

/** لونُ محطة الحالة على السكة: يفرّق «جديد» و«قيد التنفيذ» و«ينتظر قراراً» حيث تجمعها hub_tone في «تنبيه» */
class StatusHue
{
    private const WORDS = [
        'graphite' => ['غير ', 'لا يوجد', 'متوقف', 'مؤرشف'],
        'violet' => ['انتظار', 'معلق', 'معلّق', 'مراجعة', 'اعتماد'],
        'sky' => ['جديد', 'مسود', 'مخطط', 'مجدول'],
        'aqua' => ['قيد', 'تنفيذ', 'جار', 'تجريب', 'تفاوض', 'صيانة'],
        'teal' => ['يعمل', 'تعمل', 'متاح', 'مؤكد', 'حاضر', 'انعقد', 'على رأس', 'منشور', 'جاهز', 'فعال', 'فعّال', 'نجح', 'مفعّل', 'مطبَّق', 'منفَّذ', 'مستعاد', 'مُستعاد', 'محلول', 'مرحّل', 'مسجل', 'ملتزم', 'المسار'],
        'azure' => ['مرسل', 'مُرسل', 'مشغول', 'عرض سعر', 'عميل'],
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
