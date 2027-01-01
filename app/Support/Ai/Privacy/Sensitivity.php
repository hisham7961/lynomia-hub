<?php

namespace App\Support\Ai\Privacy;

use App\Support\Metrics\SalesQuestion;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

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
        'strategy_draft' => 'مسودة التحليل الاستراتيجي', 'custody_insight' => 'قراءة الجرد', 'transcribe' => 'السؤال بالصوت',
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

    /** أعلى درجات هذه الحقول: لمن يعرف ما يقرؤه بأسمائه */
    public static function of(string $module, string ...$fields): string
    {
        return Classification::highest(...array_map(fn (string $f) => self::field($module, $f), array_values($fields)));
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
        if (in_array($module, self::keys('ai_sensitivity.people'), true)) return Classification::RESTRICTED;

        return Classification::highest(Classification::CONFIDENTIAL, self::name($module));
    }

    /**
     * أفي هذه السجلّات راتبٌ أو إجازةٌ أو نحوُهما؟ يقوله حقلٌ فيها (`ai_sensitivity.raises`) ويُقرأ من القاعدة: قد يكون محجوباً
     * عن القارئ أو ممّا أسقطه حدُّ السياق. استعلامٌ لكلِّ وحدةٍ من هذه، لا لكلِّ سجلّ.
     *
     * @param  iterable<array{0: string, 1: string}>  $records  وحدةٌ ومعرّف
     */
    public static function raised(iterable $records): bool
    {
        $by = [];
        foreach ($records as [$module, $id]) if ($id !== '' && self::raises($module) !== []) $by[$module][] = $id;
        foreach ($by as $module => $ids) if (self::raising(DB::table((string) hub_mod($module)['table'])->whereIn('id', array_unique($ids)), $module)->exists()) return true;

        return false;
    }

    /**
     * ما قيمةُ حقلٍ فيه تقول إنه عن راتبِ أحدٍ أو إجازته. لوحدةٍ في `raises` وحدَها.
     *
     * @template Q of Builder
     *
     * @param  Q  $q
     * @return Q
     */
    public static function raising(Builder $q, string $module): Builder
    {
        return $q->where(function ($w) use ($module) {
            foreach (self::raises($module) as $col => $words) foreach ($words as $word) $w->orWhere($col, 'like', '%' . $word . '%');
        });
    }

    /** @return array<string, list<string>> عمودٌ ⇒ كلماتٌ إن وردت فيه صار السجلُّ كلُّه مقيداً */
    public static function raises(string $module): array
    {
        $out = [];
        foreach ((array) config('ai_sensitivity.raises.' . $module) as $key => $words) {
            foreach ((array) (hub_mod($module)['fields'] ?? []) as $f) if (($f['key'] ?? null) === $key) $out[(string) ($f['col'] ?? $key)] = preg_split('/\s+/', trim((string) $words)) ?: [];
        }

        return $out;
    }

    /** نتيجةُ أداةٍ من «اسأل Hub» كما دخلت السياق، وما رُشِّحت به (`level`) @param array<string, mixed> $result */
    public static function result(array $result): string
    {
        $module = (string) ($result['module'] ?? '');
        $rows = array_values(array_filter((array) ($result['rows'] ?? []), 'is_array'));
        if (self::raised(array_map(fn (array $r) => [(string) ($r['module'] ?? $module), (string) ($r['id'] ?? '')], $rows))) return Classification::RESTRICTED;

        return Classification::highest((string) ($result['level'] ?? Classification::PUBLIC), self::read((string) ($result['tool'] ?? ''), $module, $rows));
    }

    /** @param list<array<string, mixed>> $rows */
    private static function read(string $tool, string $module, array $rows): string
    {
        return match ($tool) {
            'hub_list', 'hub_record' => Classification::highest(...array_map(fn (array $r) => self::fields($module, $r), $rows)),
            'hub_search', 'hub_semantic' => Classification::highest(...array_map(fn (array $r) => self::name((string) ($r['module'] ?? '')), $rows)),
            'hub_findings', 'hub_waiting', 'hub_proposals', 'hub_impact' => Classification::highest(...array_map(fn (array $r) => self::about((string) ($r['module'] ?? '')), $rows)),
            default => self::listed((string) config('ai_sensitivity.tools.' . $tool)),
        };
    }

    /** نصٌّ كتبه إنسان: سريٌّ لأنه قد يسمّي أحداً، ومقيدٌ إن حمل هاتفاً أو بريداً أو رقمَ هوية يخرج معه (`Minimiser` يخفيه إن شُغّل) */
    public static function said(string $text): string
    {
        return Minimiser::level() !== Minimiser::OFF || self::personal($text) === [] ? Classification::CONFIDENTIAL : Classification::RESTRICTED;
    }

    /**
     * ما في هذا النصِّ من أرقامٍ تخصّ أشخاصاً. وما يقول حقلُه إنه رمزُ شيءٍ فليس منها.
     *
     * @return list<array{0: string, 1: int}> كما في `ContactDetails::in`
     */
    public static function personal(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');

        return array_values(array_filter(ContactDetails::in($text), fn (array $c) => ! self::isCodeAt($text, $c[0], $c[1])));
    }

    /**
     * أرمزُ شيءٍ هذا الرقم؟ يقوله حقلُه: `"barcode":"6281234567890"`، أو موضعُه في اسم صنفٍ أو حسابٍ كما تكتبهما الأدوات:
     * `"item":"عطر العود (62812345)"` و`"account":"40010001 مبيعات"`. وآيبانٌ أو هاتفٌ في الحقل نفسِه يبقى رقمَ شخص.
     */
    private static function isCodeAt(string $text, string $number, int $from): bool
    {
        // أوّلُ القيمة: آخرُ علامة اقتباسٍ قبله ليست من نصِّها (`24\"`)
        $at = $from;
        do $at = $at > 0 ? strrpos($text, '"', $at - 1 - strlen($text)) : false; while ($at !== false && $at > 0 && $text[$at - 1] === '\\');
        $before = $at === false ? '' : substr($text, max(0, $at - 80), min(80, $at));
        if (preg_match('/"(\w+)"\s*:\s*$/', $before, $m) !== 1) return false;

        [$first, $after] = [$at === $from - 1, substr($text, $from + strlen($number), 6)];
        if ($first && str_starts_with($after, '"')) return self::isCode($m[1]);
        if ($first && $m[1] === 'account') return ctype_digit($number) && preg_match('/^ \p{L}/u', mb_scrub($after, 'UTF-8')) === 1;

        return ($m[1] === 'item' || str_ends_with($before, '"dimension":"' . SalesQuestion::BY['product'] . '","label":'))
            && str_starts_with($after, ')"') && preg_match('/^\([0-9][0-9 .\-]*$/', ltrim($number, '(') === $number ? $text[$from - 1] . $number : $number) === 1;
    }

    /** أفي هذا الذي سيخرج رقمُ شخص؟ يُقرأ كلُّ نصٍّ فيه إلا أسماءَ الأدوار والأدوات والملفاتِ المرمّزة */
    public static function anyPersonal(mixed $out): bool
    {
        if (is_string($out)) return ! str_starts_with($out, 'data:') && self::personal(Minimiser::plain($out)) !== [];
        if (is_array($out)) foreach ($out as $key => $v) if (! in_array($key, Minimiser::NOT_TEXT, true) && self::anyPersonal($v)) return true;

        return false;
    }

    /** أحقلُ رمزٍ أو تاريخٍ أو رقمِ مستند هذا؟ يُقرأ من السجلّ: كلُّ وحدةٍ فيها هذا الحقلُ لا تكتب فيه نصّاً حرّاً عن أحد */
    private static function isCode(string $key): bool
    {
        if ($key === 'id' || in_array($key, self::keys('ai_sensitivity.numbers'), true)) return true;
        $seen = false;
        foreach (hub_modules() as $module => $def) {
            foreach ((array) ($def['fields'] ?? []) as $f) {
                if (($f['key'] ?? null) !== $key) continue;
                if (in_array($f['type'] ?? '', ['text', 'ta', 'tags', 'sec'], true) && Classification::exceeds(self::field((string) $module, $key), Classification::INTERNAL)) return false;
                $seen = true;
            }
        }

        return $seen;
    }

    /** @return list<string> */
    private static function keys(string $config): array
    {
        return preg_split('/\s+/', trim((string) config($config))) ?: [];
    }

    private static function listed(string $level): string
    {
        return Classification::known($level) ? $level : Classification::RESTRICTED;
    }
}
