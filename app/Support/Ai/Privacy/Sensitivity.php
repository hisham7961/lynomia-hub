<?php

namespace App\Support\Ai\Privacy;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/Classification.php
 *
 * ما درجةُ هذا الذي سيُرسَل؟ يقرأ `config/ai_sensitivity.php` وحدَه، وما ليس فيه «مقيد».
 */
final class Sensitivity
{
    /** كلُّ ميزةٍ في `config/ai_sensitivity.php › features` كما تُقال للمدير */
    public const FEATURES = [
        'probe' => 'فحص النماذج', 'ask' => '«اسأل Hub»', 'assist' => 'مساعد الصياغة', 'brain' => 'البحث بالمعنى',
        'workforce' => 'الموظفون الرقميون', 'report_digest' => 'ملخص التقارير اليومية', 'employee_performance' => 'أداء الموظفين',
        'audit' => 'المدقق', 'dev' => 'تحليل الأخطاء البرمجية', 'followup' => 'متابعة الالتزامات', 'exec_brief' => 'موجز الأسبوع',
        'request_estimate' => 'تقدير الطلبات', 'kpi_insights' => 'قراءة المؤشرات', 'understanding' => 'فهم المشروع',
        'strategy_draft' => 'مسودة التحليل الاستراتيجي', 'custody_insight' => 'قراءة الجرد',
    ];

    /** أدنى ما تحمله هذه الميزة، و`GovernedCompletion::carrying` يرفعها بما يحمله نداءٌ بعينه */
    public static function feature(string $feature): string
    {
        return self::listed((string) config('ai_sensitivity.features.' . $feature));
    }

    public static function field(string $module, string $field): string
    {
        $in = [];
        foreach ((array) config('ai_sensitivity.modules.' . $module) as $level => $keys) {
            if (in_array($field, preg_split('/\s+/', trim((string) $keys)) ?: [], true)) $in[] = (string) $level;
        }

        return $in === [] ? Classification::RESTRICTED : Classification::highest(...$in);
    }

    /** أعلى ما في هذه القيم. الفارغُ لا يحمل شيئاً، والمعرّفُ لا يقول شيئاً @param iterable<string|int, mixed> $values */
    public static function fields(string $module, iterable $values): string
    {
        $in = [];
        foreach ($values as $key => $v) {
            if ($key !== 'id' && $v !== null && $v !== '' && $v !== []) $in[$key] = self::field($module, (string) $key);
        }

        return Classification::highest(...array_values($in));
    }

    /** اسمُ السجلّ كما تعرضه القوائمُ والبحث */
    public static function name(string $module): string
    {
        $def = hub_mod($module);
        $shown = (string) ($def['display'] ?? '');
        foreach ((array) ($def['fields'] ?? []) as $f) {
            if (($f['key'] ?? null) === $shown || ($f['col'] ?? null) === $shown) return self::field($module, (string) $f['key']);
        }

        return Classification::RESTRICTED;
    }

    /** جملةٌ عن سجلٍّ لا نعرف ما فيها (إشارة، ملاحظةُ مدقّق): سريةٌ على الأقل، ومقيدةٌ إن كان السجلُّ عن شخص */
    public static function about(?string $module): string
    {
        if ($module === null || $module === '') return Classification::CONFIDENTIAL;
        if (in_array($module, preg_split('/\s+/', (string) config('ai_sensitivity.people')) ?: [], true)) return Classification::RESTRICTED;

        return Classification::highest(Classification::CONFIDENTIAL, self::name($module));
    }

    /** نتيجةُ أداةٍ من «اسأل Hub» كما دخلت السياق @param array<string, mixed> $result */
    public static function result(array $result): string
    {
        $tool = (string) ($result['tool'] ?? '');
        $module = (string) ($result['module'] ?? '');
        $rows = array_filter((array) ($result['rows'] ?? []), 'is_array');

        return match ($tool) {
            'hub_list', 'hub_record' => Classification::highest(...array_map(fn (array $r) => self::fields($module, $r), array_values($rows))),
            'hub_search', 'hub_semantic' => Classification::highest(...array_map(fn (array $r) => self::name((string) ($r['module'] ?? '')), array_values($rows))),
            'hub_findings' => Classification::highest(...array_map(fn (array $r) => self::about((string) ($r['module'] ?? '')), array_values($rows))),
            default => self::listed((string) config('ai_sensitivity.tools.' . $tool)),
        };
    }

    /** نصٌّ كتبه إنسان: سريٌّ لأنه قد يسمّي أحداً، ومقيدٌ إن حمل هاتفاً أو بريداً أو رقمَ هوية يخرج معه (`Minimiser` يخفيه إن شُغّل) */
    public static function said(string $text): string
    {
        return Minimiser::level() !== Minimiser::OFF || ContactDetails::in($text) === [] ? Classification::CONFIDENTIAL : Classification::RESTRICTED;
    }

    private static function listed(string $level): string
    {
        return Classification::known($level) ? $level : Classification::RESTRICTED;
    }
}
