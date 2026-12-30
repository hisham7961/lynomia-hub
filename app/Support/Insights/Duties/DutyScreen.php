<?php

namespace App\Support\Insights\Duties;

use App\Models\AiProposal;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Policy;
use App\Models\User;
use App\Models\WrittenVersion;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;

/** ما تعرضه شاشةُ الامتثال والجوال: ما يحتاج قراراً هذا الأسبوع أوّلاً، ثم القوائم */
final class DutyScreen
{
    public const TABS = ['week' => 'هذا الأسبوع', 'duties' => 'الالتزامات', 'risks' => 'المخاطر', 'plans' => 'الاستمرارية', 'procedures' => 'إجراءات العمل', 'calendar' => 'التقويم'];

    private const WEEK = 7;

    /** أقصى ما يُعرض في «هذا الأسبوع» قبل أن يُحال إلى قائمته */
    public const MAX = 15;

    /** شركاتٌ له فيها قسمٌ واحدٌ على الأقلّ @return array<string, string> المعرّفُ ⇒ الاسم */
    public static function companies(?User $u): array
    {
        $ids = array_unique([...DutyBook::companies($u), ...RiskBook::companies($u), ...PlanBook::companies($u), ...self::procedureCompanies($u)]);

        return Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map(fn ($n) => trim((string) $n))->all();
    }

    /** ما يفتحه هذا القارئُ من الأقسام في هذه الشركة @return array<string, string> */
    public static function tabs(User $u, string $company): array
    {
        $has = ['week' => true, 'duties' => DutyBook::companies($u, [$company]) !== [], 'risks' => RiskBook::companies($u, [$company]) !== [], 'plans' => PlanBook::companies($u, [$company]) !== [],
            'procedures' => self::procedureCompanies($u, [$company]) !== []];
        $has['calendar'] = $has['duties'];

        return array_filter(self::TABS, fn (string $k) => $has[$k], ARRAY_FILTER_USE_KEY);
    }

    /** @param list<string>|null $only @return list<string> */
    private static function procedureCompanies(?User $u, ?array $only = null): array
    {
        if ($u === null || hub_is_client($u) || ! hub_can($u, 'policies', 'v')) return [];
        $mine = hub_company_ids($u);

        return CompanyFeatures::onlyEnabled(DutyBook::FEATURE, $only === null ? $mine : ($mine === null ? $only : array_values(array_intersect($only, $mine))));
    }

    /**
     * @return array{duties: list<array<string, mixed>>, counts: array<string, int>, risks: list<array<string, mixed>>, totals: array{known: array<string, string>, unknown: int},
     *     plans: list<array<string, mixed>>, procedures: list<array<string, mixed>>, week: list<array<string, mixed>>, people: array<string, string>}
     */
    public static function read(User $u, string $company): array
    {
        $duties = DutyBook::forReader($u, $company);
        $risks = RiskBook::forReader($u, $company);
        $plans = PlanBook::forReader($u, $company);
        $procedures = self::procedures($u, $company);
        $people = User::withTrashed()->whereIn('id', array_values(array_unique(array_filter(array_column([...$duties, ...$risks, ...$plans, ...$procedures], 'owner_id')))))->pluck('name', 'id')->all();

        return ['duties' => $duties, 'counts' => DutyBook::counts($duties), 'risks' => $risks, 'totals' => RiskBook::totals($risks), 'plans' => $plans, 'procedures' => $procedures,
            'week' => self::week($u, $company, $duties, $risks, $plans), 'people' => $people];
    }

    /** @return list<array<string, mixed>> إجراءاتُ العمل ونسختُها النافذة وما ينتظر */
    public static function procedures(User $u, string $company): array
    {
        if (self::procedureCompanies($u, [$company]) === []) return [];
        $rows = hub_scope(Policy::query(), 'policies', $u)->where('company_id', $company)->where('cat', Written::PROCEDURE)
            ->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', 'مؤرشفة'))->orderBy('title')->orderBy('id')->get();
        $versions = WrittenVersion::where('module', Policy::MODULE)->whereIn('record_id', $rows->pluck('id'))->orderBy('number')->orderBy('id')->get()->groupBy('record_id');

        return $rows->map(function (Policy $p) use ($versions) {
            $v = $versions[$p->id] ?? collect();
            $live = $v->firstWhere('state', 'in_force');
            $review = $p->review_date?->toDateString();

            return ['id' => (string) $p->id, 'title' => (string) $p->title, 'owner_id' => $p->owner_id ?: null, 'version' => $live?->number, 'approved_on' => $live?->approved_at?->toDateString(),
                'waiting' => $v->contains('state', 'waiting'), 'draft' => $v->contains('state', 'draft'), 'review' => $review, 'review_late' => $review !== null && $review < today()->toDateString(),
                'claimed' => $live === null && $p->status === 'سارية', 'ack' => (bool) $p->ack_required];
        })->values()->all();
    }

    /**
     * الأعجلُ أوّلاً. وما كثر من صنفٍ واحدٍ لا يحتاج كلٌّ منه قراراً مستقلّاً (بلا دليل، لم يُقيَّم) سطرٌ واحدٌ بعدده.
     *
     * @param  list<array<string, mixed>>  $duties
     * @param  list<array<string, mixed>>  $risks
     * @param  list<array<string, mixed>>  $plans
     * @return list<array{kind: string, tone: string, title: string, why: string, act: string, day: ?string, days: ?int, owner_id: ?string, module: ?string, id: ?string, tab: string, url: string}>
     */
    private static function week(User $u, string $company, array $duties, array $risks, array $plans): array
    {
        $out = [];
        $add = function (string $kind, string $tone, array $r, string $why, string $act, ?string $day, ?int $days, string $tab, string $anchor = '') use (&$out) {
            $out[] = ['kind' => $kind, 'tone' => $tone, 'title' => $r['title'], 'why' => $why, 'act' => $act, 'day' => $day, 'days' => $days, 'owner_id' => $r['owner_id'] ?? null, 'module' => $r['module'], 'id' => $r['id'],
                'tab' => $tab, 'url' => route('m.show', [$r['module'], $r['id']]) . $anchor];
        };
        $sum = function (int $n, string $what, string $title, string $why, string $act, string $tab, array $q = []) use (&$out, $company) {
            if ($n > 0) $out[] = ['kind' => 'many', 'tone' => '', 'title' => $title . ': ' . Counted::of($n, $what), 'why' => $why, 'act' => $act, 'day' => null, 'days' => null, 'owner_id' => null, 'module' => null, 'id' => null,
                'tab' => $tab, 'url' => route('compliance.board', ['company' => $company, 'tab' => $tab] + $q)];
        };
        foreach ($duties as $d) {
            if ($d['state'] === DutyJudge::LATE) $add('duty', 'bad', $d, $d['why'], 'جدّده وأسنِد دليلَه', $d['deadline'], $d['days'], 'duties', '#proof');
            elseif ($d['state'] === DutyJudge::SOON && $d['days'] !== null && $d['days'] <= self::WEEK) $add('duty', 'wn', $d, $d['why'], 'جدّده قبل موعده', $d['deadline'], $d['days'], 'duties', '#proof');
        }
        foreach ($plans as $p) {
            if ($p['state'] === 'late') $add('plan', 'bad', $p, $p['last'] ? 'آخرُ تمرينٍ في ' . $p['last']['day'] : 'لم تُتمرَّن منذ اعتمادها', 'مرّنها وسجّل النتيجة', $p['due'], $p['days'], 'plans', '#written');
            elseif ($p['state'] === 'failed') $add('plan', 'bad', $p, 'آخرُ تمرينٍ في ' . $p['last']['day'] . ' لم ينجح', 'عالج ما كُشف ثم أعد التمرين', null, null, 'plans', '#written');
            elseif ($p['state'] === 'soon' && $p['days'] <= self::WEEK) $add('plan', 'wn', $p, 'موعدُ تمرينها ' . $p['due'], 'رتّب التمرين', $p['due'], $p['days'], 'plans', '#written');
        }
        $unrated = 0;
        foreach ($risks as $r) {
            if ($r['late'] || ((int) $r['score'] >= 12 && $r['needs'] !== null)) $add('risk', 'bad', $r, $r['needs'], $r['late'] ? 'راجعه وحدّد موعداً تالياً' : 'اكتب ضابطاً ومسؤولاً', $r['review_on'], $r['review_on'] === null ? null : (int) today()->diffInDays($r['review_on'], false), 'risks');
            elseif ($r['needs'] !== null) $unrated++;
        }
        foreach (self::waiting($u, $company) as $p) $add('version', 'wn', ['module' => 'policies', 'id' => (string) $p->id, 'title' => (string) $p->title], $p->cat . '، نسخةٌ جديدةٌ كتبها غيرُك', 'اقرأها واعتمدها أو أعدها', null, null, $p->cat === Written::PLAN ? 'plans' : 'procedures', '#written');
        foreach (self::extracted($u, $company) as $c) $add('extract', 'wn', ['module' => 'contracts', 'id' => (string) $c->id, 'title' => (string) $c->title], 'التزاماتٌ استُخرجت من ملفّه بمقاطعها', 'اختر ما يُضاف منها', null, null, 'duties', '#followup');

        usort($out, fn (array $a, array $b) => [$a['tone'] === 'bad' ? 0 : 1, $a['day'] ?? '9999', $a['title'], (string) $a['id']] <=> [$b['tone'] === 'bad' ? 0 : 1, $b['day'] ?? '9999', $b['title'], (string) $b['id']]);
        $c = DutyBook::counts($duties);
        $sum($c[DutyJudge::NONE], 'duty', 'بلا دليل', 'ما كُتب عنها قولٌ لا يُبرَز لأحد', 'أسنِد أدلّتَها', 'duties', ['state' => DutyJudge::NONE]);
        $sum($c[DutyJudge::UNKNOWN], 'duty', 'حالتُها غيرُ معروفة', 'ينقصها موعدٌ أو تاريخُ دليل', 'أكمل ما ينقصها', 'duties', ['state' => DutyJudge::UNKNOWN]);
        $sum($unrated, 'risk', 'بلا تقييمٍ أو موعد مراجعة', 'لا يُرتَّب خطرٌ بلا احتمالٍ وأثر', 'أكمل تقييمَها', 'risks');
        $sum(count(array_filter($plans, fn (array $p) => $p['state'] === 'draft')), 'plan', 'بلا نسخةٍ معتمدة', 'خطّةٌ لم تُعتمد لا يُرجع إليها يومَ العطل', 'أكملها وأرسلها للاعتماد', 'plans');

        return $out;
    }

    /** ما ينتظر اعتمادَ هذا القارئ هو @return list<Policy> */
    private static function waiting(User $u, string $company): array
    {
        if (! hub_can($u, 'policies', 'v')) return [];
        $out = [];
        foreach (WrittenVersion::where('module', Policy::MODULE)->where('company_id', $company)->where('state', 'waiting')->orderBy('sent_at')->orderBy('id')->limit(50)->get() as $v) {
            $p = Policy::query()->find($v->record_id);
            if ($p !== null && Written::mayApprove($u, $p, $v)) $out[] = $p;
        }

        return $out;
    }

    /** @return list<Contract> */
    private static function extracted(User $u, string $company): array
    {
        if (! hub_can($u, 'obligations', 'a') || ! hub_can($u, 'contracts', 'v')) return [];
        $ids = AiProposal::query()->where('kind', ContractDuties::KIND)->where('status', 'open')->orderBy('created_at')->orderBy('id')->pluck('record_id');
        $out = [];
        foreach (hub_scope(Contract::query(), 'contracts', $u)->where('company_id', $company)->whereIn('id', $ids)->orderBy('id')->limit(20)->get() as $c) {
            /** @var Contract $c */
            if (ContractDuties::openFor($u, $c) !== null) $out[] = $c;
        }

        return $out;
    }
}
