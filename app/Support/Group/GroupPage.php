<?php

namespace App\Support\Group;

use App\Models\Company;
use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupRun;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Metrics\Books\Ledger;
use App\Support\Platform\CompanyFeatures;

/** ما تعرضه شاشتا المجموعات، وقد مرّ كلُّه من `Groups` */
final class GroupPage
{
    /** @return array<string, mixed> */
    public static function index(User $u): array
    {
        $today = now()->toDateString();
        $groups = Groups::query($u, $today, $today)->with(['members' => fn ($m) => $m->during($today, $today)->orderByDesc('is_head')->orderBy('from_day')->orderBy('id')])->orderBy('name')->orderBy('id')->get();
        $mine = Groups::reach($u);

        $last = [];
        foreach ($groups->whereNull('archived_at') as $g) {
            $r = Runs::of($u, $g)->first(fn (object $x) => $x instanceof GroupRun && $x->state === 'approved' && $x->replaced_at === null);
            if ($r instanceof GroupRun) $last[(string) $g->id] = ['run' => $r, 'touched' => Runs::touched($u, $r) !== []];
        }

        return ['last' => $last, 'groups' => $groups->whereNull('archived_at')->values(), 'archived' => $groups->whereNotNull('archived_at')->values(), 'names' => Groups::names($u, $groups->pluck('members')->flatten()->pluck('company_id')->map('strval')),
            'companies' => Groups::mayWrite($u) ? self::named($u, $mine) : [], 'any' => $mine !== [], 'shut' => self::shut($u)];
    }

    /**
     * مجموعاتٌ أُطفئت القدرةُ لأحد أعضائها فلا تُقرأ، للمالك وحدَه: هو من يفعّلها، وغيرُه لا يُقال له.
     *
     * @return array<string, list<string>> المجموعةُ ⇒ شركاتُها المطفأة
     */
    private static function shut(User $u): array
    {
        if (! hub_is_owner($u)) return [];
        $out = [];
        $on = CompanyFeatures::onlyEnabled(Groups::FEATURE);
        $today = now()->toDateString();
        foreach (CompanyGroup::query()->whereNull('archived_at')->with(['members' => fn ($m) => $m->during($today, $today)->orderBy('id')])->orderBy('name')->orderBy('id')->get() as $g) {
            $off = array_values(array_diff($g->members->pluck('company_id')->map('strval')->all(), $on));
            if ($off !== []) $out[$g->name] = array_values(Groups::names($u, $off));
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function show(User $u, string $id, string $day): array
    {
        $day = Ledger::isDay($day) ? $day : now()->toDateString();
        $g = Groups::find($u, $id, $day, $day);
        $members = Groups::members($g, $day, $day);
        $ids = $members->pluck('company_id')->map('strval')->all();
        $may = $g->archived_at === null && Groups::mayWrite($u) && Groups::reachesAll($u, $g);
        $all = $may ? $g->members()->orderByDesc('is_head')->orderBy('from_day')->orderBy('id')->get() : collect();

        return ['runs' => $runs = Runs::of($u, $g), 'marks' => Runs::marks($u, $runs), 'figures' => Runs::areReady() && Statement::denied($u) === null, 'g' => $g, 'day' => $day, 'members' => $members, 'names' => Groups::names($u, [...$ids, ...$all->pluck('company_id')->map('strval')]), 'may' => $may, 'interests' => self::interests($u, $members, $day),
            'mayReopen' => $g->archived_at !== null && Groups::mayWrite($u) && Groups::reachesAll($u, $g), 'other' => $all->reject(fn ($m) => $members->contains('id', $m->id))->values(),
            'joinable' => $may ? array_diff_key(self::named($u, Groups::reach($u)), array_flip($ids)) : []];
    }

    /**
     * نسبةُ الأمِّ في كلِّ عضو. الملّاكُ من الخاصّ، فلا تُقرأ إلا لمن يراه في كيانات الأعضاء كلِّها.
     *
     * @param  \Illuminate\Support\Collection<int, CompanyGroupMember>  $members
     * @return array<string, array{percent: ?string, why: ?string}>|null null = ليست لهذا القارئ
     */
    public static function interests(User $u, $members, string $day): ?array
    {
        $ids = $members->pluck('company_id')->map('strval')->all();
        if (! self::seesOwners($u, $ids)) return null;

        return (new Interests((string) $members->firstWhere('is_head', true)?->company_id, $ids, $day))->all();
    }

    /** أيرى الملّاكَ في ملفّات هذه الشركات كلِّها؟ وما لا ملفَّ له مفعَّلاً لا يُخفى منه شيء @param list<string> $companies */
    public static function seesOwners(User $u, array $companies): bool
    {
        return hub_can($u, 'companies', EntityScope::PRIVATE) && array_diff(CompanyFeatures::onlyEnabled(EntityScope::FEATURE, $companies), EntityScope::privateCompanyIds($u, $companies)) === [];
    }

    /** @param list<string> $ids @return array<string, string> */
    private static function named(User $u, array $ids): array
    {
        $sorted = Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('id')->map('strval')->all();

        return Groups::names($u, $sorted);
    }
}
