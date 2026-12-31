<?php

namespace App\Support\Insights\Strategy\Flow;

use App\Models\Strategy\ProcessLimit;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\Counted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * أين يقف العمل: كم يقف الآن في كلِّ مرحلة، وكم بقي فيها ما خرج منها، والمهلةُ إن اتُّفق على واحدة. يُحسب مما يقرؤه
 * القارئُ من سجلات الشركة، بلا أسماء من يعمل فيها. و«متأخر» ما جاوز مهلةً كتبها إنسانٌ وحدَه، ولا يُقال هنا سببٌ لشيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Operations/{Looks,WhatStandsOut,Views/ProcessView}.php
 *
 * @phpstan-import-type Path from Stays
 */
final class FlowBook
{
    /** المدةُ التي يُقاس ما خرج فيها من كلِّ مرحلة، ومثلُها قبلها للمقارنة */
    public const DAYS = [30 => 'آخر 30 يوماً', 90 => 'آخر 3 أشهر', 180 => 'آخر 6 أشهر'];

    /** أقلُّ من هذا يُقال عددُه ولا يُقال وسيطُه: حالتان لا تصفان ما هو معتاد */
    public const FEW = 5;

    /** أقصى ما يُقرأ مما لم ينتهِ، الأقدمُ أولاً، ومثلُه مما انتهى، الأحدثُ أولاً. وما بعده يُقال عددُه */
    private const MOST = 3000;

    private const OLDEST = 10;

    /** العملياتُ التي يقرأ هذا الحسابُ سجلاتِها وحالَها @return list<string> */
    public static function open(User $u, string $companyId): array
    {
        if (! SectionAccess::mayRead(SectionAccess::VALUE, $u, $companyId)) return [];

        return array_values(array_filter(array_keys(Stages::ALL), fn (string $m) => hub_can($u, $m, 'v') && hub_field_mode($u, $m, 'status') !== 'hide'));
    }

    /** @return list<array<string, mixed>> كلُّ عمليةٍ فيها عملٌ يقف أو تحرّك في المدة، أو نقصٌ يُقال */
    public static function all(User $u, string $companyId, int $days): array
    {
        $out = array_map(fn (string $m) => self::one($u, $companyId, $m, $days), self::open($u, $companyId));

        return array_values(array_filter($out, fn (array $p) => $p['standing'] > 0 || $p['passed'] > 0 || $p['unmeasured'] !== []));
    }

    /** @return array<string, mixed> */
    public static function one(User $u, string $companyId, string $module, int $days): array
    {
        abort_unless(in_array($module, self::open($u, $companyId), true), 404);
        $until = now()->getTimestamp();
        $from = $until - $days * 86400;
        $before = $from - $days * 86400;
        [$rows, $more] = self::rows($u, $companyId, $module, $before);
        $paths = Stays::of($module, $rows);
        $limits = self::limits($companyId, $module);
        $stages = [];
        foreach (Stages::open($module) as $s) $stages[$s] = ['now' => [], 'unknown_now' => 0, 'took' => [], 'took_before' => []];
        $whole = $wholeBefore = [];
        $lost = ['cut' => 0, 'odd' => 0, 'closed' => 0];
        $back = $moved = 0;
        foreach ($rows as $r) {
            $p = $paths[(string) $r->id];
            if ($p['stage'] === null) $lost['odd']++;
            elseif (isset($stages[$p['stage']]) && ! $r->archived) {
                if ($p['since'] === null) $stages[$p['stage']]['unknown_now']++;
                else $stages[$p['stage']]['now'][(string) $r->id] = $until - $p['since'];
            }
            $cut = false;
            foreach ($p['stays'] as $s) {
                if ($s['to'] < $before || ! isset($stages[$s['stage'] ?? ''])) continue;
                if ($s['from'] !== null) $stages[$s['stage']][$s['to'] >= $from ? 'took' : 'took_before'][] = $s['to'] - $s['from'];
                elseif ($s['to'] >= $from) $cut = true;
            }
            if ($cut) $lost['cut']++;
            if ($p['done'] !== null && $p['born'] !== null && $p['done'] >= $before) {
                if ($p['stays'] === [] && $p['done'] === $p['born']) $lost['closed'] += $p['done'] >= $from ? 1 : 0;
                elseif ($p['done'] >= $from) $whole[] = max(0, $p['done'] - $p['born']);
                else $wholeBefore[] = max(0, $p['done'] - $p['born']);
            }
            if (array_filter($p['moves'], fn (int $at) => $at >= $from)) {
                $moved++;
                if (array_filter($p['back'], fn (int $at) => $at >= $from)) $back++;
            }
        }
        $total = array_sum(array_map(fn (array $s) => array_sum($s['took']), $stages));
        $told = [];
        foreach ($stages as $name => $s) $told[] = self::stage($module, $name, $s, $total, $limits[$name] ?? null);
        $none = self::rowsOf($u, $module, null, $before)?->count() ?? 0;

        return ['module' => $module, 'name' => Stages::name($module), 'company_id' => $companyId, 'days' => $days, 'stages' => $told, 'standing' => $standing = array_sum(array_column($told, 'standing')), 'late' => $late = array_sum(array_column($told, 'late')), 'now' => self::now($standing, $late),
            'passed' => $moved, 'whole' => self::took($whole, $wholeBefore), 'back' => $back, 'where' => self::where($told), 'oldest' => self::oldest($u, $module, $rows, $stages, $limits), 'unmeasured' => self::unmeasured($lost, array_sum(array_column($stages, 'unknown_now')), $none, $more)];
    }

    /** ما جاوز المهلةَ الآن: للحارس، بلا قارئ. والمهمةُ الخاصّة لا تُعدّ: عددُها خبرٌ عنها */
    public static function lateIn(string $companyId, string $module, string $stage, int $days): int
    {
        $limit = now()->subDays($days);
        $q = DB::table((string) hub_mod($module)['table'])->whereNull('deleted_at')->where('created_at', '<', $limit)->whereNotIn('status', Stages::ALL[$module]['done'])->where(fn ($w) => $w->where('archived', false)->orWhereNull('archived'));
        if ($module === 'tasks') $q->where(fn ($w) => $w->where('private', false)->orWhereNull('private'));
        $rows = self::ofCompany($q, $module, $companyId)->orderBy('id')->get(['id', 'status', 'created_at'])->all();

        return count(array_filter(Stays::of($module, $rows), fn (array $p) => $p['stage'] === $stage && $p['since'] !== null && $p['since'] < $limit->getTimestamp()));
    }

    /** المهلُ القائمة لهذه العملية @return array<string, ProcessLimit> بمرحلتها */
    public static function limits(string $companyId, string $module): array
    {
        $q = ProcessLimit::query()->where('company_id', $companyId)->where('module', $module);
        $q->whereNull('ended_at')->orderBy('id');

        return $q->get()->keyBy('stage')->all();
    }

    /** @return array{0: list<\stdClass>, 1: int} السجلاتُ وما لم يُقرأ منها */
    private static function rows(User $u, string $companyId, string $module, int $since): array
    {
        $q = self::rowsOf($u, $module, $companyId, $since);
        if ($q === null) return [[], 0];
        $total = (clone $q)->count();
        ['title' => [$title, $key], 'at' => $at, 'done' => $done] = Stages::ALL[$module];
        $cols = ['id', 'status', 'created_at', 'archived', ...($at === null ? [] : ["{$at} as at"]), ...(hub_field_mode($u, $module, $key) === 'hide' ? [] : ["{$title} as title"])];
        $over = (clone $q)->whereIn('status', $done)->orderByDesc('updated_at')->orderBy('id')->limit(self::MOST)->get($cols)->all();
        $rows = [...$q->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', $done))->orderBy('updated_at')->orderBy('id')->limit(self::MOST)->get($cols)->all(), ...$over];

        return [$rows, $total - count($rows)];
    }

    /** ما لم ينتهِ، وما تحرّك منذ أول المدتين. و`$companyId` فارغاً ما لا شركةَ له، فلا يُنسب إلى واحدة */
    private static function rowsOf(User $u, string $module, ?string $companyId, int $since): ?Builder
    {
        $q = hub_read($module, $u);
        if ($q === null) return null;
        $q->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', Stages::ALL[$module]['done'])->orWhere('updated_at', '>=', date('Y-m-d H:i:s', $since)));

        return self::ofCompany($q, $module, $companyId);
    }

    private static function ofCompany(Builder $q, string $module, ?string $companyId): Builder
    {
        if (($col = hub_company_col($module)) !== null) return $companyId === null ? $q->whereNull($col) : $q->where($col, $companyId);
        $via = (array) hub_company_via($module);
        $of = fn ($s) => $s->select('id')->from($via['table'])->when($companyId !== null, fn ($w) => $w->where($via['ref'], $companyId), fn ($w) => $w->whereNotNull($via['ref']));

        return $companyId === null ? $q->where(fn ($w) => $w->whereNull($via['col'])->orWhereNotIn($via['col'], $of)) : $q->whereIn($via['col'], $of);
    }

    /** @param array{now: array<string, int>, unknown_now: int, took: list<int>, took_before: list<int>} $s @return array<string, mixed> */
    private static function stage(string $module, string $name, array $s, int $total, ?ProcessLimit $limit): array
    {
        $most = $limit === null ? null : $limit->days * 86400;
        $of = ['name' => $name, 'others' => Stages::waitsOnOthers($module, $name), 'standing' => count($s['now']) + $s['unknown_now'], 'oldest' => $s['now'] === [] ? null : max($s['now']),
            'share' => $total > 0 ? (int) round(array_sum($s['took']) * 100 / $total) : null, 'limit' => $limit?->days,
            'late' => $most === null ? 0 : count(array_filter($s['now'], fn (int $t) => $t > $most)), 'kept' => $most === null ? null : count(array_filter($s['took'], fn (int $t) => $t <= $most))] + self::took($s['took'], $s['took_before']);

        return $of + ['said' => self::said($of)];
    }

    private static function now(int $standing, int $late): string
    {
        return ($standing === 0 ? 'لا شيءَ يقف الآن' : 'يقف الآن ' . Counted::of($standing, 'record')) . match (true) {
            $late === 0 => '',
            $late < $standing => '، وجاوز المهلةَ ' . Counted::of($late, 'record'),
            $standing === 1 => '، وجاوز مهلتَه',
            $standing === 2 => '، وكلاهما جاوز مهلتَه',
            default => '، وكلُّها جاوزت مهلتَها',
        } . '.';
    }

    /** ما يقف في المرحلة الآن @param array<string, mixed> $s */
    private static function said(array $s): string
    {
        return implode(' ', array_filter([
            $s['standing'] === 0 ? 'لا شيءَ يقف فيها الآن.' : 'يقف فيها الآن ' . Counted::of($s['standing'], 'record') . ($s['oldest'] === null ? '.' : ($s['standing'] === 1 ? '، منذ ' : '، أقدمُها منذ ') . Stays::said($s['oldest']) . '.'),
            $s['limit'] === null ? null : 'مهلتُها ' . Counted::of($s['limit'], 'day') . ($s['late'] ? '، وجاوزها ' . Counted::of($s['late'], 'record') . '.' : ($s['standing'] ? '، ولم يجاوزها شيء.' : '.')),
            $s['others'] ? 'ننتظر فيها غيرَنا.' : null,
        ]));
    }

    /** الوسيطُ ومعه عددُ ما قيس، والمتوسطُ بجانبه: واقفٌ سنةً يرفع المتوسطَ وحدَه @param list<int> $now @param list<int> $before @return array{count: int, median: ?int, mean: ?int, was: ?int, was_count: int} */
    private static function took(array $now, array $before): array
    {
        $enough = count($now) >= self::FEW;

        return ['count' => count($now), 'median' => $enough ? Stays::median($now) : null, 'mean' => $enough ? intdiv(array_sum($now), count($now)) : null, 'was' => count($before) >= self::FEW ? Stays::median($before) : null, 'was_count' => count($before)];
    }

    /** أين يمرُّ أكثرُ الوقت؟ @param list<array<string, mixed>> $stages */
    private static function where(array $stages): ?string
    {
        $top = null;
        foreach ($stages as $s) if ($s['share'] !== null && ($top === null || $s['share'] > $top['share'])) $top = $s;
        if ($top === null) return null;
        $cases = Counted::of($top['count'], 'record');
        $half = $top['median'] === null ? null : 'نصفُ ما خرج منها بقي فيها ' . Stays::said($top['median']) . " أو أكثر، من {$cases}.";
        if (count($stages) === 1) return $half === null ? "لم يخرج من «{$top['name']}» إلا {$cases}، فلا يُقال كم يبقى فيها العملُ عادةً." : "«{$top['name']}»: {$half}";

        return "أكثرُ الوقت يمرُّ في «{$top['name']}»" . ($top['others'] ? '، وننتظر فيها غيرَنا' : '') . ": {$top['share']}٪ منه. " . ($half ?? "ولم يخرج منها إلا {$cases}.");
    }

    /** @param list<\stdClass> $rows @param array<string, array{now: array<string, int>, unknown_now: int, took: list<int>, took_before: list<int>}> $stages @param array<string, ProcessLimit> $limits @return list<array{id: string, title: ?string, url: string, stage: string, age: int, late: bool}> */
    private static function oldest(User $u, string $module, array $rows, array $stages, array $limits): array
    {
        $ages = $in = [];
        foreach ($stages as $name => $s) foreach ($s['now'] as $id => $age) [$ages[$id], $in[$id]] = [$age, $name];
        // ما جاوز مهلتَه أولاً، ثم الأقدم
        $late = fn (string $id) => isset($limits[$in[$id]]) && $ages[$id] > $limits[$in[$id]]->days * 86400;
        $ids = array_map('strval', array_keys($ages));
        usort($ids, fn (string $a, string $b) => [$late($b), $ages[$b], $a] <=> [$late($a), $ages[$a], $b]);
        $titles = array_column($rows, 'title', 'id');

        return array_map(fn (string $id) => ['id' => $id, 'title' => filled($titles[$id] ?? null) ? (string) $titles[$id] : null, 'url' => route('m.show', [$module, $id]), 'stage' => $in[$id], 'age' => $ages[$id], 'late' => $late($id)], array_slice($ids, 0, self::OLDEST));
    }

    /** ما نقصه وقتٌ أو شركة، ولماذا @param array{cut: int, odd: int, closed: int} $lost @return list<string> */
    private static function unmeasured(array $lost, int $standing, int $none, int $more): array
    {
        $n = fn (int $c) => Counted::of($c, 'record');

        return array_values(array_filter([
            $standing ? 'لا يُعرف منذ متى يقف ' . $n($standing) . ': لا قيدَ في سجل التدقيق بدخول المرحلة.' : null,
            $lost['cut'] ? 'خرج من مرحلةٍ لا يُعرف متى بدأت ' . $n($lost['cut']) . '، فلم يُحسب وقتُها.' : null,
            $lost['odd'] ? 'بلا حالٍ، أو بحالٍ ليست من حالات الوحدة: ' . $n($lost['odd']) . '.' : null,
            $lost['closed'] ? 'سُجّل منتهياً من يومه، فلا مدةَ له: ' . $n($lost['closed']) . '.' : null,
            $none ? 'بلا شركة، فلا يُحسب في هذه الشركة ولا في غيرها: ' . $n($none) . '.' : null,
            $more ? 'بقي مما لم يُقرأ لكثرته ' . $n($more) . '.' : null,
        ]));
    }
}
