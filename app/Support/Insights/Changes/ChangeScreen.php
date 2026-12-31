<?php

namespace App\Support\Insights\Changes;

use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;

/**
 * **«ما تغيّر»** — قارئٌ واحدٌ للويب والجوال و«اسأل Hub». يُحسب الآن من المصدر بحقِّ القارئ، ولا يُقرأ من التنبيه المحفوظ:
 * فمن سُحب منه حقٌّ لا يبقى له جواب.
 *
 * وما حُجب عن القارئ يُذكر باسم كاشفه أنه محجوب، ولا يُقال إن فيه شيئاً.
 */
final class ChangeScreen
{
    /** @return array<string, string> المعرّفُ ⇒ الاسم */
    public static function companies(?User $u, ?string $only = null): array
    {
        $on = CompanyFeatures::onlyEnabled(ChangeCatalogue::FEATURE, $only === null ? null : [$only]);   // المفعَّلُ أوّلاً: لا تُسأل حقوقٌ لشاشةٍ لم تُفعَّل لأحد
        $ids = $on === [] ? [] : MirrorScope::hubCompanies($u, $on);

        return $ids === [] ? [] : Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /**
     * @return array{company: string, groups: array<string, array{label: string, items: list<array<string, mixed>>}>, hidden: list<string>, plan: list<array<string, mixed>>, count: int, says: string}
     */
    public static function read(User $u, string $companyId): array
    {
        $s = ChangeScope::for($u, $companyId);
        $mine = ChangeCatalogue::readable($u, $companyId);
        $groups = $all = [];
        $n = $unknown = 0;
        foreach ($mine as $what) $all[$what] = ChangeCatalogue::read($what, $s);
        $told = self::alerts($companyId, array_merge([], ...array_values(array_map(fn (ChangeAnswer $a) => $a->changes, $all))));
        foreach ($all as $what => $a) {
            $group = ChangeCatalogue::group($what);
            $groups[$group] ??= ['label' => ChangeCatalogue::GROUPS[$group]['label'], 'items' => []];
            $groups[$group]['items'][] = self::item($companyId, $what, $a, $told);
            $n += count($a->changes);
            $unknown += (int) ($a->state === ChangeAnswer::UNKNOWN);
        }
        $plan = PlanDrift::for($u, $companyId);

        return ['company' => $companyId, 'groups' => $groups, 'hidden' => array_values(array_map(ChangeCatalogue::title(...), array_diff(array_keys(ChangeCatalogue::ALL), $mine))), 'plan' => $plan, 'count' => $n,
            'says' => self::says($n, $unknown, count($plan), count($mine))];
    }

    /**
     * ملاحظةٌ واحدةٌ الآن. `change` فارغٌ إن زالت، والجوابُ كلُّه null إن لم يكن الكاشفُ لهذا القارئ.
     *
     * @return array{item: array<string, mixed>, change: ?array<string, mixed>}|null
     */
    public static function one(User $u, string $companyId, string $what, string $of): ?array
    {
        if (! isset(self::companies($u, $companyId)[$companyId]) || ! in_array($what, ChangeCatalogue::readable($u, $companyId), true)) return null;
        $a = ChangeCatalogue::read($what, ChangeScope::for($u, $companyId));
        $item = self::item($companyId, $what, $a, self::alerts($companyId, $a->changes));

        return ['item' => $item, 'change' => collect($item['changes'])->firstWhere('of', $of)];
    }

    /** حالاتُ مجموعةٍ كما يراها هذا القارئُ الآن، ليُتابعها قبل أن يمرّ الرصد @return list<string> */
    public static function keys(User $u, string $companyId, string $group): array
    {
        $out = [];
        $s = ChangeScope::for($u, $companyId);
        foreach (array_intersect(ChangeCatalogue::of($group), ChangeCatalogue::readable($u, $companyId)) as $what) foreach (ChangeCatalogue::read($what, $s)->changes as $c) $out[] = $c->key();

        return $out;
    }

    private static function says(int $n, int $unknown, int $plans, int $of): string
    {
        if ($of === 0) return 'لا تقرأ مصدرَ أيٍّ من هذه الأرقام.';
        $plan = $plans === 0 ? '' : ' والخطةُ أو الموازنةُ دون المكتوب في ' . Counted::after($plans, 'case') . '.';

        return ($n === 0 ? ($unknown > 0 ? 'لا شيءَ لوحظ فيما عُرف.' : 'لا شيءَ لوحظ.') : Counted::of($n, 'note') . ' تستحقّ نظرة.') . ($unknown > 0 ? " وما لم يُعرف: {$unknown} من {$of}، بسببه أدناه." : '') . $plan;
    }

    /** @param array<string, array<string, mixed>> $told @return array<string, mixed> */
    private static function item(string $companyId, string $what, ChangeAnswer $a, array $told): array
    {
        return ['what' => $what, 'title' => ChangeCatalogue::title($what), 'rule' => ChangeCatalogue::rule($what), 'state' => $a->state, 'reason' => $a->reason, 'period' => self::dates($a->period), 'against' => self::dates($a->against), 'notes' => $a->notes, 'judged' => $a->judged,
            'changes' => array_map(fn (Change $c) => self::told($companyId, $c, $told), $a->changes)];
    }

    /** @param array<string, array<string, mixed>> $told @return array<string, mixed> */
    private static function told(string $companyId, Change $c, array $told): array
    {
        return ['what' => $c->what, 'of' => $c->subject, 'title' => $c->title, 'body' => $c->body, 'severity' => $c->severity, 'facts' => $c->facts, 'source' => $c->source, 'period' => self::dates($c->period), 'against' => self::dates($c->against),
            'open' => $c->open, 'open_label' => $c->openLabel, 'link' => ChangeWatch::link($companyId, $c), 'alert' => $told[$c->key()] ?? null];
    }

    /** @return array{from: string, to: string}|null */
    private static function dates(?DateRange $r): ?array
    {
        return $r === null ? null : ['from' => $r->from(), 'to' => $r->to()];
    }

    /**
     * أنُبّه عنها، ومنذ متى، ومن أقرّ بها؟
     *
     * @param  list<Change>  $changes
     * @return array<string, array{since: string, by: ?string, on: ?string}> بمفتاح الحالة
     */
    private static function alerts(string $companyId, array $changes): array
    {
        $keys = [];
        foreach ($changes as $c) $keys[(new ChangeWatch(ChangeCatalogue::group($c->what)))->key($companyId, $c->key())] = $c->key();
        if ($keys === []) return [];
        $rows = DB::table('alert_instances')->whereNull('rule_id')->whereIn('dedup_key', array_map('strval', array_keys($keys)))->where('status', '!=', 'resolved')->orderBy('id')->get(['dedup_key', 'first_at', 'acknowledged_by', 'acknowledged_at']);
        $names = User::withTrashed()->whereIn('id', $rows->pluck('acknowledged_by')->filter()->unique()->values()->all())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $r) $out[$keys[$r->dedup_key]] = ['since' => substr((string) $r->first_at, 0, 10), 'by' => $names[$r->acknowledged_by] ?? null, 'on' => $r->acknowledged_at === null ? null : substr((string) $r->acknowledged_at, 0, 10)];

        return $out;
    }
}
