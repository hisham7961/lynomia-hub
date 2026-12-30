<?php

namespace App\Support\Insights\Strategy;

use App\Models\User;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;

/**
 * ما يراه هذا القارئُ من سطور الخطة، محسوبةً الآن أو محفوظةً في مراجعة: الحقُّ يُسأل عند كلِّ عرض.
 * من لا يقرأ السجلَّ المرتبط لا يعرف اسمَه ولا رقمَه ولا حالَه، ولا يدخل سطرُه في العدّ الذي يُقال له.
 */
final class PlanView
{
    /** @param  list<array<string, mixed>>  $lines @return list<array<string, mixed>> */
    public static function lines(User $u, string $companyId, array $lines): array
    {
        return self::many($u, $companyId, [$lines])[0];
    }

    /**
     * سطورُ اليوم ومراجعاتٌ معاً: الحقوقُ تُقرأ مرةً لها كلِّها
     *
     * @param  list<list<array<string, mixed>>>  $sets
     * @return list<list<array<string, mixed>>>
     */
    public static function many(User $u, string $companyId, array $sets): array
    {
        $ids = ['okrs' => [], 'projects' => [], 'krs' => []];
        $people = $areas = $from = [];
        foreach ($sets as $lines) foreach ($lines as $l) {
            if ($l['module'] !== null && $l['record_id'] !== null) $ids[$l['module']][$l['record_id']] = true;
            if ($l['person_id'] !== null) $people[$l['person_id']] = true;
            if ($l['kind'] === 'measure') $areas[$l['area']] = true;
            foreach ($l['parts'] as $p) {
                $ids['krs'][$p['id']] = true;
                if (($p['src']['source'] ?? null) === 'metric') $from[$p['src']['src_module']][$p['src']['src_record']] = true;
            }
        }
        $modes = [];
        $by = ['records' => array_map(fn ($m) => self::known($u, $m, array_map('strval', array_keys($ids[$m]))), array_combine(array_keys($ids), array_keys($ids))),
            'sources' => array_combine(array_keys($from), array_map(fn ($m) => self::known($u, (string) $m, array_map('strval', array_keys($from[$m])), false), array_keys($from))),
            'people' => User::withTrashed()->whereIn('id', array_keys($people))->pluck('name', 'id')->all(), 'areas' => array_map(fn ($a) => self::area($u, (string) $a, $companyId), array_combine(array_keys($areas), array_keys($areas))),
            'see' => function (string $field) use ($u, &$modes): bool {
                return $modes[$field] ??= hub_field_mode($u, ...explode('.', $field)) !== 'hide';
            }];

        return array_map(fn ($lines) => array_map(fn ($l) => self::one($u, $l, $by), $lines), $sets);
    }

    /** @param array<string, mixed> $l @param array<string, mixed> $by @return array<string, mixed> */
    private static function one(User $u, array $l, array $by): array
    {
        $see = $by['see'];
        $l['person'] = $by['people'][$l['person_id'] ?? ''] ?? null;
        $l['link'] = null;
        $guarded = $l['guarded'];
        unset($l['guarded']);
        if ($l['kind'] === 'measure') return $by['areas'][$l['area']] ? $l : self::hidden($l, 'مؤشر مالي', 'أرقامُه لمن يقرأ مصدرَه');
        if ($l['module'] === null) return $l;

        $at = $by['records'][$l['module']][$l['record_id']] ?? null;
        if ($at === null) {
            // حُذف مشروعُها قبل هذا السطر: لا اسمَ فيه ولا رقمَ يُحجب
            if ($l['kind'] === 'initiative' && $l['record_name'] === null) return ['record_id' => null] + $l;
            if ($l['kind'] === 'goal') return self::hidden($l, 'هدفٌ لا يظهر لحسابك', 'لا تقرأ هذا الهدف');

            return ['name' => $l['name']] + self::hidden($l, '', 'حالُها من مشروعٍ لا يظهر لحسابك');
        }
        // المحذوفُ غيرُ المحجوب: من كان يقرؤه يقرأ ما كُتب عنه
        if ($at === 'live') $l['link'] = route('m.show', [$l['module'], $l['record_id']]);
        elseif (! str_contains((string) $l['why'], 'حُذف')) $l['notes'][] = $l['kind'] === 'goal' ? 'حُذف الهدفُ من سجله بعد ذلك.' : 'حُذف المشروعُ بعد ذلك.';
        foreach ($guarded as [$field, $text]) if ($see($field)) $l['notes'][] = $text;

        if ($l['kind'] === 'initiative') {
            if (! $see('projects.name')) $l['record_name'] = null;
            // ما يُستخرج من التقدم يُحجب معه: الحالُ والسببُ المكتوبُ لها
            $byWord = $l['record_name'] === null && $l['record_status'] === null || in_array($l['record_status'], ['متوقف', 'ملغى', 'مكتمل'], true);
            if (! $see('projects.status')) return self::blind($l, 'حالُ المشروع محجوبةٌ عن دورك');

            return $see('projects.progress') || $byWord ? $l : self::blind($l, 'تقدمُ المشروع محجوبٌ عن دورك', $l['record_status']);
        }
        if (! $see('okrs.title')) $l['name'] = 'هدفٌ عنوانُه محجوب';
        // وموعدُه المحجوب لا يُستخرج من المنتظر
        if (! $see('okrs.due')) $l['due'] = $l['expected'] = null;
        if (! $see('okrs.start')) $l['from'] = $l['expected'] = null;
        if (! $see('okrs.status') && $l['why'] === 'أُلغي في سجل الأهداف') $l = self::blind($l, 'حالُ الهدف محجوبةٌ عن دورك');
        if (! $see('okrs.progress')) $l = self::blind($l, 'التقدمُ محجوبٌ عن دورك');
        $all = count($l['parts']);
        $l['parts'] = self::parts($u, $l['parts'], $by);
        if (count($l['parts']) < $all) $l['notes'][] = 'بعضُ نتائجه لا يظهر لحسابك.';

        return $l;
    }

    /** سطرٌ يُقرأ اسمُه ولا يُقرأ حالُه، ولا ما كُتب عن تأخّره @param array<string, mixed> $l @return array<string, mixed> */
    private static function blind(array $l, string $why, ?string $status = null): array
    {
        return ['pct' => null, 'expected' => null, 'as_of' => null, 'source' => null, 'record_status' => $status, 'state' => 'withheld', 'why' => $why, 'notes' => [], 'said' => null] + $l;
    }

    /** أيقرأ هذا المجالَ الماليَّ في هذه الشركة؟ بابُه بابُ شاشته نفسُه */
    public static function area(?User $u, string $area, string $companyId): bool
    {
        return ($area === 'books' ? MirrorScope::areaCompanies('books', $u, [$companyId]) : MirrorScope::hubCompanies($u, [$companyId])) !== [];
    }

    /** كم في كلِّ حال، بترتيب ما يُسأل عنه أولاً @param list<array<string, mixed>> $lines @return array<string, int> */
    public static function counts(array $lines): array
    {
        $n = array_count_values(array_column($lines, 'state'));

        return array_filter(array_map(fn ($s) => $n[$s] ?? 0, array_combine(array_keys(PlanStanding::STATES), array_keys(PlanStanding::STATES))));
    }

    /** الجملةُ الأولى في كلِّ سطح @param list<array<string, mixed>> $lines */
    public static function sentence(array $lines): string
    {
        $n = self::counts($lines);
        $seen = array_sum($n) - ($n['withheld'] ?? 0);
        if ($seen === 0) return $lines === [] ? 'لا هدفَ في الخطة ولا مؤشرَ ولا مبادرة، فلا يُقال أين نحن منها.' : 'لا يظهر لحسابك ما يقيس هذه الخطة.';
        $late = array_sum(array_intersect_key($n, array_flip(PlanStanding::LATE)));
        $good = ($n['on_track'] ?? 0) + ($n['done'] ?? 0);
        $say = [$late ? "تأخر {$late} من {$seen}" : ($good ? 'لا شيءَ متأخر' : null), $good ? "على المسار أو تحقق {$good}" : null,
            isset($n['unknown']) ? "لا نعرف حالَ {$n['unknown']}" : null, isset($n['not_started']) ? "لم يبدأ موعدُ {$n['not_started']}" : null];

        return implode('، و', array_filter($say)) . '.' . (isset($n['withheld']) ? ' وفي الخطة ما لا يظهر لحسابك.' : '');
    }

    /** @return array<string, mixed> */
    private static function hidden(array $l, string $name, string $why): array
    {
        return array_intersect_key($l, array_flip($l['kind'] === 'goal' ? ['kind', 'key'] : ['kind', 'key', 'from', 'due', 'person', 'person_id', 'goals', 'area']))
            + ['name' => $name, 'state' => 'withheld', 'why' => $why, 'parts' => [], 'notes' => []] + array_fill_keys(array_keys($l), null);
    }

    /** @param list<array<string, mixed>> $parts @param array<string, mixed> $by @return list<array<string, mixed>> */
    private static function parts(User $u, array $parts, array $by): array
    {
        $see = $by['see'];
        $out = [];
        foreach ($parts as $p) {
            if (! isset($by['records']['krs'][$p['id']])) continue;
            if (! $see('krs.title')) $p['name'] = 'نتيجةٌ اسمُها محجوب';
            $source = self::source($u, (array) $p['src'], $by['sources']);
            if (! $source || ! $see('krs.currentValue')) $p = ['value' => null, 'pct' => null, 'as_of' => null, 'why' => $source ? 'قيمتُها محجوبةٌ عن دورك' : 'قيمتُها من وحدةٍ لا تظهر لحسابك'] + $p;
            if (! $see('krs.targetValue')) [$p['target'], $p['start'], $p['pct']] = [null, null, null];
            if (! $see('krs.startValue')) $p['start'] = null;
            if (! $see('krs.weight')) $p['weight'] = null;
            unset($p['src']);
            $out[] = $p;
        }

        return $out;
    }

    /** أيقرأ هذا الحسابُ ما تُحسب منه النتيجة؟ @param array<string, mixed> $s @param array<string, array<string, string>> $records */
    private static function source(User $u, array $s, array $records): bool
    {
        $reads = fn (string $m, ?string $col = null) => hub_can($u, $m, 'v') && (blank($col) || hub_field_mode($u, $m, (string) $col) !== 'hide');
        switch ($s['source'] ?? null) {
            case 'manual': return true;
            case 'metric': return isset($records[$s['src_module']][$s['src_record']]);
            case 'kpi':
                foreach (['a', 'b'] as $k) {
                    $f = $s['formula'][$k] ?? null;
                    if (is_array($f) && ! $reads(hub_str($f['module'] ?? ''), hub_str($f['col'] ?? ''))) return false;
                }

                return true;
            default: return $reads((string) ($s['src_module'] ?? ''), $s['src_col'] ?? null);
        }
    }

    /**
     * ما يقرؤه هذا الحسابُ من هذه السجلات: `live` قائم، و`gone` حُذف وكان له أن يقرأه
     *
     * @param  list<string>  $ids
     * @param  bool  $planned  سجلٌّ من شركة الخطة: ما مُحي صفُّه منها يُقرأ ما بقي عنه، ومن يصل إلى هنا يقرأ الشركةَ كلَّها (`PlanAccess::denied`)
     * @return array<string, string>
     */
    private static function known(User $u, string $module, array $ids, bool $planned = true): array
    {
        $open = $ids === [] ? null : hub_read($module, $u);
        if ($open === null) return [];
        $out = array_fill_keys($open->whereIn('id', $ids)->pluck('id')->map('strval')->all(), 'live');
        if (($rest = array_values(array_diff($ids, array_keys($out)))) === []) return $out;
        $table = hub_mod($module)['table'];
        $there = DB::table($table)->whereIn('id', $rest)->pluck('id')->map('strval')->all();
        $gone = $there === [] || ! hub_has_col($table, 'deleted_at') ? [] : hub_scope(DB::table($table)->whereNotNull('deleted_at'), $module, $u)->whereIn('id', $there)->pluck('id')->map('strval')->all();

        return $out + array_fill_keys([...$gone, ...($planned ? array_diff($rest, $there) : [])], 'gone');
    }
}
