<?php

namespace App\Support\Insights\Strategy\Flow;

/**
 * العملياتُ التي نقيسها ومراحلُها. المرحلةُ حالةُ السجل كما في سجلِّ الوحدات، وما يُنهي العملَ منها مكتوبٌ هنا. والحالةُ
 * التي تُضاف إلى الوحدة مرحلةٌ مفتوحة إلى أن تُكتب في `done`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Operations/{Processes,Definition}.php
 */
final class Stages
{
    /** الوحدةُ ⇒ ما يُنهي عملَها، وما ينتظر فيه العملُ غيرَنا، وعمودُ وقت النهاية وأيُّ الحالات تكتبه، وعمودُ اسم السجل ومفتاحُ حقله */
    public const ALL = [
        'tickets' => ['done' => ['محوّلة لمهمة', 'تم الحل', 'مغلقة'], 'others' => ['بانتظار العميل'], 'at' => null, 'stamps' => [], 'title' => ['subject', 'subject']],
        'requests' => ['done' => ['منفَّذ', 'مرفوض'], 'others' => [], 'at' => null, 'stamps' => [], 'title' => ['title', 'title']],
        'purchases' => ['done' => ['مستلم', 'مرتجع', 'ملغى'], 'others' => ['أُرسل للمورد'], 'at' => 'received_at', 'stamps' => ['مستلم'], 'title' => ['doc_no', 'no']],
        'approvals' => ['done' => ['معتمد', 'مرفوض', 'ملغى'], 'others' => [], 'at' => 'decided_at', 'stamps' => ['معتمد', 'مرفوض'], 'title' => ['title', 'title']],
        'tasks' => ['done' => ['مكتملة', 'منجزة', 'ملغاة'], 'others' => [], 'at' => 'completed_at', 'stamps' => ['مكتملة', 'منجزة'], 'title' => ['title', 'title']],
    ];

    /** @var array<string, array<string, string>> المطبَّعُ ⇒ الاسمُ كما في السجل */
    private static array $names = [];

    /** مراحلُ العمل المفتوحة بترتيبها في الوحدة @return list<string> */
    public static function open(string $module): array
    {
        return array_values(array_filter(self::names($module), fn (string $s) => ! self::ends($module, $s)));
    }

    /** المرحلةُ من حال السجل كما كُتب، أو null لحالٍ ليست من حالات الوحدة */
    public static function of(string $module, ?string $status): ?string
    {
        return self::names($module)[hub_ar_norm($status)] ?? null;
    }

    public static function ends(string $module, string $stage): bool
    {
        return in_array($stage, self::ALL[$module]['done'], true);
    }

    public static function waitsOnOthers(string $module, string $stage): bool
    {
        return in_array($stage, self::ALL[$module]['others'], true);
    }

    /** أيكتب عمودُ وقت النهاية عند هذه الحال؟ */
    public static function stamps(string $module, string $stage): bool
    {
        return in_array($stage, self::ALL[$module]['stamps'], true);
    }

    /** اسمُ العملية كما يُعرف في القائمة */
    public static function name(string $module): string
    {
        return (string) hub_mod($module)['label'];
    }

    /** @return array<string, string> */
    private static function names(string $module): array
    {
        if (isset(self::$names[$module])) return self::$names[$module];
        $field = collect((array) hub_mod($module)['fields'])->firstWhere('key', 'status');
        $all = array_map('strval', array_values((array) ($field['options'] ?? [])));

        return self::$names[$module] = array_combine(array_map(hub_ar_norm(...), $all), $all);
    }
}
