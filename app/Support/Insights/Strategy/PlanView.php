<?php

namespace App\Support\Insights\Strategy;

use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\User;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Collection;

/**
 * ما يراه هذا القارئُ من سطور الخطة، محسوبةً الآن أو محفوظةً في مراجعة: الحقُّ يُسأل عند كلِّ عرض.
 * من لا يقرأ السجلَّ المرتبط لا يعرف اسمَه ولا رقمَه ولا حالَه، ولا يدخل سطرُه في العدّ الذي يُقال له.
 */
final class PlanView
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function lines(User $u, string $companyId, array $lines): array
    {
        $of = fn (string $module) => array_values(array_unique(array_filter(array_column(array_filter($lines, fn ($l) => $l['module'] === $module), 'record_id'))));
        $open = ['okrs' => self::open($u, 'okrs', $of('okrs')), 'projects' => self::open($u, 'projects', $of('projects'))];
        $krIds = array_values(array_filter(array_merge([], ...array_map(fn ($l) => array_column($l['parts'], 'id'), $lines))));
        $krs = KeyResult::whereIn('id', self::open($u, 'krs', $krIds))->get()->keyBy('id');
        $people = \App\Models\User::withTrashed()->whereIn('id', array_filter(array_column($lines, 'person_id')))->pluck('name', 'id');
        $see = fn (string $m, string $f) => hub_field_mode($u, $m, $f) !== 'hide';

        return array_map(function (array $l) use ($u, $companyId, $open, $krs, $people, $see) {
            $l['person'] = $people[$l['person_id'] ?? ''] ?? null;
            $l['link'] = null;
            if ($l['kind'] === 'measure') return self::area($u, (string) $l['area'], $companyId) ? $l : self::hidden($l, 'مؤشر مالي', 'أرقامُه لمن يقرأ مصدرَه');
            if ($l['module'] === null) return $l;

            $gone = $l['record_name'] === null && $l['kind'] === 'initiative';   // حُذف مشروعُها: لا اسمَ ولا رقمَ يُحجب
            if (! in_array($l['record_id'], $open[$l['module']], true)) {
                if ($gone) return ['record_id' => null] + $l;
                if ($l['kind'] === 'goal') return self::hidden($l, 'هدفٌ لا يظهر لحسابك', 'لا تقرأ هذا الهدف');

                return ['name' => $l['name']] + self::hidden($l, '', 'حالُها من مشروعٍ لا يظهر لحسابك');
            }
            $l['link'] = route('m.show', [$l['module'], $l['record_id']]);
            if ($l['kind'] === 'initiative') {
                if (! $see('projects', 'name')) $l['record_name'] = null;
                if (! $see('projects', 'progress')) [$l['pct'], $l['expected']] = [null, null];

                return $see('projects', 'status') ? $l : ['pct' => null, 'expected' => null, 'record_status' => null, 'state' => 'withheld', 'why' => 'حالُ المشروع محجوبةٌ عن دورك'] + $l;
            }
            if (! $see('okrs', 'title')) $l['name'] = 'هدفٌ عنوانُه محجوب';
            if (! $see('okrs', 'progress')) $l = ['pct' => null, 'expected' => null, 'state' => 'withheld', 'why' => 'التقدمُ محجوبٌ عن دورك', 'notes' => []] + $l;
            $all = count($l['parts']);
            $l['parts'] = self::parts($u, $l['parts'], $krs, $see);
            if (count($l['parts']) < $all) $l['notes'][] = 'بعضُ نتائجه لا يظهر لحسابك.';

            return $l;
        }, $lines);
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
        $say = [$late ? "تأخر {$late} من {$seen}" : ($good ? 'لا شيءَ متأخر' : null), $good ? "{$good} على المسار أو تحقق" : null,
            isset($n['unknown']) ? "{$n['unknown']} لا نعرف حالَه" : null, isset($n['not_started']) ? "{$n['not_started']} لم يبدأ موعدُه" : null];

        return implode('، ', array_filter($say)) . '.' . (isset($n['withheld']) ? ' وفي الخطة ما لا يظهر لحسابك.' : '');
    }

    /** @return array<string, mixed> */
    private static function hidden(array $l, string $name, string $why): array
    {
        return array_intersect_key($l, array_flip(['kind', 'key', 'from', 'due', 'person', 'person_id', 'goals', 'area']))
            + ['name' => $name, 'state' => 'withheld', 'why' => $why, 'parts' => [], 'notes' => []] + array_fill_keys(array_keys($l), null);
    }

    /** @param list<array<string, mixed>> $parts @param Collection<string, KeyResult> $krs @return list<array<string, mixed>> */
    private static function parts(User $u, array $parts, Collection $krs, callable $see): array
    {
        $out = [];
        foreach ($parts as $p) {
            $kr = $krs[$p['id']] ?? null;
            if ($kr === null) continue;
            if (! $see('krs', 'title')) $p['name'] = 'نتيجةٌ اسمُها محجوب';
            $source = self::source($u, $kr);
            if (! $source || ! $see('krs', 'currentValue')) $p = ['value' => null, 'pct' => null, 'as_of' => null, 'why' => $source ? 'قيمتُها محجوبةٌ عن دورك' : 'قيمتُها من وحدةٍ لا تظهر لحسابك'] + $p;
            if (! $see('krs', 'targetValue')) [$p['target'], $p['start'], $p['pct']] = [null, null, null];
            $out[] = $p;
        }

        return $out;
    }

    /** أيقرأ هذا الحسابُ ما تُحسب منه النتيجة؟ */
    private static function source(User $u, KeyResult $kr): bool
    {
        $reads = fn (string $m, ?string $col = null) => hub_can($u, $m, 'v') && (blank($col) || hub_field_mode($u, $m, (string) $col) !== 'hide');
        switch (hub_kr_source($kr)) {
            case 'manual': return true;
            case 'metric': return self::open($u, (string) $kr->src_module, [(string) $kr->src_record]) !== [];
            case 'kpi':
                $f = (array) KpiDef::whereKey($kr->kpi_id)->value('formula');
                foreach (['a', 'b'] as $k) {
                    if (is_array($f[$k] ?? null) && ! $reads(hub_str($f[$k]['module'] ?? ''), hub_str($f[$k]['col'] ?? ''))) return false;
                }

                return true;
            default: return $reads((string) $kr->src_module, $kr->src_col);
        }
    }

    /** @param list<string> $ids @return list<string> */
    private static function open(User $u, string $module, array $ids): array
    {
        return $ids === [] ? [] : (hub_read($module, $u)?->whereIn('id', $ids)->pluck('id')->map('strval')->all() ?? []);
    }
}
