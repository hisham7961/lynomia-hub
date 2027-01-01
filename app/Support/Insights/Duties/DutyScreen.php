<?php

namespace App\Support\Insights\Duties;

use App\Support\Platform\Modules\FieldMask;
use App\Models\AiProposal;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Policy;
use App\Models\User;
use App\Models\WrittenVersion;
use App\Support\Insights\Duties\Filings\FilingActions;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Law\LawDates;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Illuminate\Pagination\LengthAwarePaginator;

/** ما تعرضه شاشةُ الامتثال والجوال: ما يحتاج قراراً هذا الأسبوع أوّلاً، ثم القوائم */
final class DutyScreen
{
    public const TABS = ['week' => 'هذا الأسبوع', 'duties' => 'الالتزامات', 'filings' => 'التقديمات', 'risks' => 'المخاطر', 'plans' => 'الاستمرارية', 'procedures' => 'إجراءات العمل', 'calendar' => 'التقويم'];

    private const WEEK = 7;

    /** صفوفُ الصفحة الواحدة في القوائم */
    private const PER = 50;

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
        $has = ['week' => true, 'duties' => DutyBook::companies($u, [$company]) !== [], 'filings' => FilingBook::companies($u, [$company]) !== [], 'risks' => RiskBook::companies($u, [$company]) !== [], 'plans' => PlanBook::companies($u, [$company]) !== [],
            'procedures' => self::procedureCompanies($u, [$company]) !== []];
        $has['calendar'] = $has['duties'];

        return array_filter(self::TABS, fn (string $k) => $has[$k], ARRAY_FILTER_USE_KEY);
    }

    /** @param list<string>|null $only @return list<string> */
    private static function procedureCompanies(?User $u, ?array $only = null): array
    {
        if ($u === null || hub_is_client($u) || ! hub_can($u, 'policies', 'v') || FieldMask::hidden('policies', ['cat', 'status'], $u)) return [];   // وجودُ السياسة هنا يقول تصنيفَها وحالتَها
        $mine = hub_company_ids($u);

        return CompanyFeatures::onlyEnabled(DutyBook::FEATURE, $only === null ? $mine : ($mine === null ? $only : array_values(array_intersect($only, $mine))));
    }

    /**
     * `law` ما فات أو اقترب في الملف القانوني (`LawDates`): مواعيدُ بلا دليلٍ يُنتظر، فلا تدخل عدَّ الالتزامات.
     *
     * @return array{duties: list<array<string, mixed>>, law: list<array<string, mixed>>, counts: array<string, int>, risks: list<array<string, mixed>>, closed_bare: list<array{id: string, title: string}>, totals: array{known: array<string, string>, unknown: int, note: ?string},
     *     plans: list<array<string, mixed>>, procedures: list<array<string, mixed>>, filings: list<array<string, mixed>>, week: list<array<string, mixed>>, people: array<string, string>}
     */
    public static function read(User $u, string $company): array
    {
        $duties = DutyBook::forReader($u, $company);
        $risks = RiskBook::forReader($u, $company);
        $plans = PlanBook::forReader($u, $company);
        $procedures = self::procedures($u, $company);
        $law = LawDates::due($u, [$company]);
        $filings = FilingBook::forReader($u, $company);
        $people = User::withTrashed()->whereIn('id', array_values(array_unique(array_filter(array_column([...$duties, ...$law, ...$risks, ...$plans, ...$procedures], 'owner_id')))))->pluck('name', 'id')->all();

        return ['duties' => $duties, 'law' => $law, 'counts' => DutyBook::counts($duties), 'risks' => $risks, 'closed_bare' => RiskBook::closedBare($u, $company), 'totals' => RiskBook::totals($risks) + ['note' => RiskBook::totalsNote($risks)], 'plans' => $plans, 'procedures' => $procedures, 'filings' => $filings,
            'week' => self::week($u, $company, $duties, $risks, $plans, $law, $filings), 'people' => $people];
    }

    /** @param list<array<string, mixed>> $rows @return LengthAwarePaginator<int, array<string, mixed>> */
    public static function page(array $rows): LengthAwarePaginator
    {
        $page = max(1, min(LengthAwarePaginator::resolveCurrentPage(), (int) ceil(count($rows) / self::PER)));

        return (new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::PER, self::PER), count($rows), self::PER, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]))->withQueryString();
    }

    /** @return list<array<string, mixed>> إجراءاتُ العمل ونسختُها النافذة وما ينتظر */
    public static function procedures(User $u, string $company): array
    {
        if (self::procedureCompanies($u, [$company]) === []) return [];
        $rows = hub_scope(Policy::query(), 'policies', $u)->where('company_id', $company)->where('cat', Written::PROCEDURE)
            ->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', 'مؤرشفة'))->orderBy('title')->orderBy('id')->get();
        $versions = WrittenVersion::where('module', Policy::MODULE)->whereIn('record_id', $rows->pluck('id'))->orderBy('number')->orderBy('id')->get()->groupBy('record_id');
        $hide = array_map(fn (string $f) => hub_field_mode($u, 'policies', $f) === 'hide', ['title' => 'title', 'owner' => 'ownerId', 'review' => 'reviewDate', 'status' => 'status']);

        return $rows->map(function (Policy $p) use ($versions, $hide) {
            $v = $versions[$p->id] ?? collect();
            $live = $v->firstWhere('state', 'in_force');
            $review = $hide['review'] ? null : $p->review_date?->toDateString();

            return ['id' => (string) $p->id, 'title' => $hide['title'] ? 'إجراءٌ عنوانُه محجوبٌ عنك' : (string) $p->title, 'owner_id' => $hide['owner'] ? null : ($p->owner_id ?: null), 'owner_hidden' => $hide['owner'], 'version' => $live?->number, 'approved_on' => $live?->approved_at?->toDateString(),
                'waiting' => $v->contains('state', 'waiting'), 'draft' => $v->contains('state', 'draft'), 'review' => $review, 'review_late' => $review !== null && $review < today()->toDateString(),
                'claimed' => ! $hide['status'] && $live === null && $p->status === 'سارية', 'ack' => (bool) $p->ack_required];
        })->values()->all();
    }

    /**
     * الأعجلُ أوّلاً: ما تأخّر، ثم ما دخل مهلتَه بلا دليل، ثم ما له دليلٌ ويقترب. وما كثر من صنفٍ واحدٍ لا يحتاج كلٌّ منه قراراً مستقلّاً (بلا دليل، لم يُقيَّم) سطرٌ واحدٌ بعدده.
     * `do`: أين يُنجز المطلوب، و`null` ليس لهذا القارئ. و`state`: حالُ ما جمعه سطرُ العدد، فيُفتح عليها لا على القائمة كلِّها.
     * و`unsure`: سطرٌ محجوبٌ أمرُه عن القارئ قد يكون فيه ما تأخّر، فلا يُقال معه «لا شيء متأخّر».
     *
     * @param  list<array<string, mixed>>  $duties
     * @param  list<array<string, mixed>>  $risks
     * @param  list<array<string, mixed>>  $plans
     * @param  list<array<string, mixed>>  $law
     * @param  list<array<string, mixed>>  $filings
     * @return list<array{kind: string, tone: string, title: string, why: string, act: string, day: ?string, days: ?int, owner_id: ?string, module: ?string, id: ?string, tab: string, state: ?string, unsure: bool, url: string, do: ?string, rank: int}>
     */
    private static function week(User $u, string $company, array $duties, array $risks, array $plans, array $law, array $filings): array
    {
        $out = [];
        // المطلوبُ يُفتح لمن يملكه: الدليلُ لمن يرفق، والخطرُ والخطّةُ لمن يعدّلهما. وما يُعتمد لا يصل هنا إلا من يعتمده
        $able = fn (string $m) => hub_can($u, $m, 'e') || (isset(DutyBook::SOURCES[$m]) && hub_can($u, $m, 'attach'));
        $may = fn (?string $m) => $m === null ? $able('compliance') || $able('obligations') : $able($m);
        $add = function (string $kind, string $tone, array $r, string $why, string $act, ?string $day, ?int $days, string $tab, string $anchor = '', int $rank = 2, bool $his = false) use (&$out, $may) {
            $out[] = ['do' => $his || $may($r['module']) ? ($kind === 'risk' ? route('m.edit', [$r['module'], $r['id']]) : route('m.show', [$r['module'], $r['id']]) . $anchor) : null, 'kind' => $kind, 'tone' => $tone, 'title' => $r['title'], 'why' => $why, 'act' => $act, 'day' => $day, 'days' => $days, 'owner_id' => $r['owner_id'] ?? null, 'module' => $r['module'], 'id' => $r['id'],
                'tab' => $tab, 'state' => null, 'unsure' => false, 'url' => route('m.show', [$r['module'], $r['id']]) . $anchor, 'rank' => $tone === 'bad' ? 0 : $rank];
        };
        $sum = function (int $n, string $what, string $title, string $why, string $act, string $tab, ?string $state = null, bool $dark = false) use (&$out, $company, $may) {
            $to = route('compliance.board', ['company' => $company, 'tab' => $tab] + ($state === null ? [] : ['state' => $state]));
            if ($n > 0) $out[] = ['do' => ! $dark && $may(['risk' => 'issues', 'plan' => 'policies'][$what] ?? null) ? $to : null, 'kind' => 'many', 'tone' => '', 'title' => $title . ': ' . Counted::of($n, $what), 'why' => $why, 'act' => $act, 'day' => null, 'days' => null, 'owner_id' => null, 'module' => null, 'id' => null,
                'tab' => $tab, 'state' => $state, 'unsure' => $dark, 'url' => $to, 'rank' => 3];
        };
        $named = [DutyJudge::NONE => 0, DutyJudge::UNKNOWN => 0];
        foreach ($duties as $d) {
            if ($d['state'] === DutyJudge::LATE) $add('duty', 'bad', $d, $d['why'], 'جدّده وأسنِد دليلَه', $d['deadline'], $d['days'], 'duties', '#proof');
            elseif (DutyWatch::unproven($d)) {
                $named[$d['state']]++;
                $add('duty', 'wn', $d, $d['why'], 'أسنِد دليلَه قبل موعده', $d['deadline'], $d['days'], 'duties', '#proof', 1);
            } elseif ($d['state'] === DutyJudge::SOON && $d['days'] !== null && $d['days'] <= self::WEEK) $add('duty', 'wn', $d, $d['why'], 'جدّده قبل موعده', $d['deadline'], $d['days'], 'duties', '#proof');
        }
        foreach ($law as $d) if ($d['days'] <= self::WEEK) {
            $late = $d['state'] === DutyJudge::LATE;
            $out[] = ['do' => $d['may'] ? $d['url'] : null, 'kind' => 'law', 'tone' => $late ? 'bad' : 'wn', 'title' => $d['title'], 'why' => implode('، ', array_filter([$d['kind'], $d['authority'], $d['why']])), 'act' => $d['act'], 'day' => $d['deadline'], 'days' => $d['days'],
                'owner_id' => $d['owner_id'], 'module' => $d['module'], 'id' => $d['id'], 'tab' => 'duties', 'state' => null, 'unsure' => false, 'url' => $d['url'], 'rank' => $late ? 0 : 1];
        }
        // والتقديمُ يُقال لمن يقدر عليه: قراراً، أو تسجيلَ ما اعتُمد، أو سنداً وإيصالاً سقطا
        foreach (FilingActions::mine($u, $filings, $company) as [$f, $act]) $add('filing', 'wn', ['module' => 'compliance', 'id' => $f['item_id'], 'title' => $f['title']], "تقديمُ الفترة من {$f['from']} إلى {$f['to']}: " . $f['needs'], $act, $f['due'], $f['due'] === null ? null : (int) today()->diffInDays($f['due'], false), 'filings', '#filings', 1, true);
        foreach ($plans as $p) {
            if ($p['state'] === 'late') $add('plan', 'bad', $p, $p['last'] ? 'آخرُ تمرينٍ في ' . $p['last']['day'] : 'لم تُتمرَّن منذ اعتمادها', 'مرّنها وسجّل النتيجة', $p['due'], $p['days'], 'plans', '#written');
            elseif ($p['state'] === 'failed') $add('plan', 'bad', $p, 'آخرُ تمرينٍ في ' . $p['last']['day'] . ' لم ينجح', 'عالج ما كُشف ثم أعد التمرين', null, null, 'plans', '#written');
            elseif ($p['state'] === 'soon' && $p['days'] <= self::WEEK) $add('plan', 'wn', $p, 'موعدُ تمرينها ' . $p['due'], 'رتّب التمرين', $p['due'], $p['days'], 'plans', '#written');
        }
        $unrated = 0;
        foreach ($risks as $r) {
            if ($r['urgent']) $add('risk', 'bad', $r, $r['needs'], $r['late'] ? 'راجعه وحدّد موعداً تالياً' : 'اكتب ضابطاً ومسؤولاً', $r['review_on'], $r['review_on'] === null ? null : (int) today()->diffInDays($r['review_on'], false), 'risks');
            elseif ($r['needs'] !== null) $unrated++;
        }
        $called = fn (string $m, string $title, string $dark) => hub_field_mode($u, $m, 'title') === 'hide' ? $dark : $title;
        foreach (self::waiting($u, $company) as $p) $add('version', 'wn', ['module' => 'policies', 'id' => (string) $p->id, 'title' => $called('policies', (string) $p->title, 'نسخةٌ عنوانُها محجوبٌ عنك')], $p->cat . '، نسخةٌ جديدةٌ كتبها غيرُك', 'اقرأها واعتمدها أو أعدها', null, null, $p->cat === Written::PLAN ? 'plans' : 'procedures', '#written', 2, true);
        foreach (self::extracted($u, $company) as $c) $add('extract', 'wn', ['module' => 'contracts', 'id' => (string) $c->id, 'title' => $called('contracts', (string) $c->title, 'عقدٌ عنوانُه محجوبٌ عنك')], 'التزاماتٌ استُخرجت من ملفّه بمقاطعها', 'اختر ما يُضاف منها', null, null, 'duties', '#followup', 2, true);

        usort($out, fn (array $a, array $b) => [$a['rank'], $a['day'] ?? '9999', $a['title'], (string) $a['id']] <=> [$b['rank'], $b['day'] ?? '9999', $b['title'], (string) $b['id']]);
        $c = DutyBook::counts($duties);
        $sum($c[DutyJudge::NONE] - $named[DutyJudge::NONE], 'duty', $named[DutyJudge::NONE] ? 'وغيرُها بلا دليل' : 'بلا دليل', 'ما كُتب عنها قولٌ لا يُبرَز لأحد', 'أسنِد أدلّتَها', 'duties', DutyJudge::NONE);
        $sum($c[DutyJudge::UNKNOWN] - $named[DutyJudge::UNKNOWN], 'duty', 'حالتُها غيرُ معروفة', 'ينقصها موعدٌ أو تاريخُ دليل', 'أكمل ما ينقصها', 'duties', DutyJudge::UNKNOWN);
        // بلا هذا السطر يقول أسبوعٌ فارغٌ «لا شيءَ متأخّر» لمن لا يرى الموعد
        $sum($c[DutyJudge::WITHHELD], 'duty', in_array(DutyBook::WITHHELD, array_column($duties, 'why'), true) ? 'موعدُها أو حالتُها محجوبٌ عنك' : 'موعدُها محجوبٌ عنك',
            'قد يكون فيها ما تأخّر', 'اسأل عنها من يرى مواعيدَها', 'duties', DutyJudge::WITHHELD, true);
        $sum(count(array_filter($risks, fn (array $r) => $r['hidden_note'] !== null)), 'risk', ($risks[0]['hidden_note'] ?? null) === RiskBook::DARK ? 'حالتُها محجوبةٌ عنك' : 'موعدُ مراجعتها محجوبٌ عنك',
            'قد يكون فيها ما تأخّر', 'اسأل عنها من يراها', 'risks', null, true);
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
            if ($p !== null && Written::mayApprove($u, $p, $v) && Written::whyNotApprove($u, $v) === null) $out[] = $p;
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
