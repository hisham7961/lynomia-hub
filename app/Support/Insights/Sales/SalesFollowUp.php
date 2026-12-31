<?php

namespace App\Support\Insights\Sales;

use App\Models\AiProposal;
use App\Models\Company;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ActionProposal;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesAnswer;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Ops\Remediation;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **مهمّةُ متابعةِ انخفاض المبيعات** — يقترحها الراصد، ويعتمدها أو يرفضها من يقرأ الأرقامَ ويملك إنشاءَ المهامّ.
 *
 * البابُ واحدٌ للويب والجوال والمساعد: الاعتمادُ مرّتين يعيد المهمّةَ نفسَها (`Remediation` بمفتاح الشركة)،
 * وما رُفض لا يعود في الوقوع نفسِه. ونصُّ المهمّة بلا مبالغ: قد تُسند إلى من لا يراها.
 */
final class SalesFollowUp implements ActionProposal
{
    public const KIND = 'sales_followup';

    public static function propose(string $companyId, SalesAnswer $a): void
    {
        $state = SalesWatch::episode($companyId);
        if ($state === null || ($t = self::task($companyId)) !== null && ! hub_is_closed($t->status)) return;
        ProposalService::proposeAction(self::KIND, $companyId, $state, self::draft($a), SalesWatch::sentence($a), 'sales-watch');
    }

    /** @return array{title: string, due: string, metric: string, from: string, to: string, comparison: string, span: string, body: string} */
    public static function draft(SalesAnswer $a): array
    {
        $name = (string) Company::query()->whereKey($a->question->companyId)->value('name_ar');

        return ['title' => mb_substr('انخفاض مبيعات ' . $name . ' ' . SalesWatch::percent($a) . '%', 0, 200),
            'due' => now()->addDays(3)->toDateString(), 'metric' => $a->question->metric,
            'from' => $a->period->from(), 'to' => $a->period->to(), 'comparison' => $a->question->comparison, 'span' => $a->period->kind,
            'body' => SalesWatch::sentence($a) . "\n\nلم يُقَس السبب. ممّا يُفحص: توفّرُ المنتج في المخزون، وسعرُه، وتوقّفُ عميلٍ أو قناة، والموسمُ مقابل العام الماضي."];
    }

    /** المهمّةُ المفتوحةُ أو الأخيرةُ لهذه الشركة، بلا نطاق */
    public static function task(string $companyId): ?Task
    {
        return Remediation::existing(SalesWatch::key($companyId));
    }

    /** ومن تمرّ مهامُّه بطابور الموافقات لا يعتمد من هنا: زرٌّ مجاورٌ لا يلتفّ على القاعدة */
    public static function mayDecide(?User $u, string $companyId): bool
    {
        return $u !== null && hub_can($u, 'tasks', 'a') && ! hub_needs_approval($u, 'tasks', 'a') && MirrorScope::hubCompanies($u, [$companyId]) !== [];
    }

    /**
     * ما تعرضه الشاشةُ والجوالُ بجانب الرقم.
     *
     * @return array{task: ?array{id: string, title: string, status: string, open: bool}, taken: bool, proposal: ?AiProposal, can_decide: bool, draft: ?array<string, string>}
     */
    public static function state(User $u, SalesAnswer $a): array
    {
        $company = $a->question->companyId;
        $t = self::task($company);
        $seen = $t !== null && hub_scope(Task::query(), 'tasks', $u)->whereKey($t->id)->exists();
        $open = $t !== null && ! hub_is_closed($t->status);
        $can = self::mayDecide($u, $company);
        $p = $can && ! $open ? ProposalService::openFor($u, 'companies', $company)->first(fn (AiProposal $x) => $x->kind === self::KIND && (new self())->stale($x) === null) : null;

        return ['task' => $seen ? ['id' => (string) $t->id, 'title' => (string) $t->title, 'status' => (string) $t->status, 'open' => $open] : null,
            'taken' => $open && ! $seen, 'proposal' => $p, 'can_decide' => $can && ! $open,
            'draft' => $can && ! $open ? ($p !== null ? self::stored($p) : ($a->state === 'ok' && $a->direction === 'down' && $a->pct !== null ? self::draft($a) : null)) : null];
    }

    /**
     * المهمّةُ بقرار إنسان: يعتمد الاقتراحَ القائمَ إن وُجد، وإلا يفتحها من رقمٍ منخفضٍ يراه الآن.
     *
     * @param  array{title?: ?string, assignee_id?: ?string, due?: ?string}  $input
     * @return array{ok: bool, why?: string, task?: Task, created?: bool}
     */
    public static function open(User $u, SalesQuestion $q, array $input): array
    {
        if (! self::mayDecide($u, $q->companyId)) return ['ok' => false, 'why' => 'المهمّة تحتاج صلاحيةَ إنشاء المهامّ ورؤيةَ أرقام هذه الشركة، بلا موافقةٍ مسبقة'];
        $had = self::task($q->companyId);
        if ($had !== null && ! hub_is_closed($had->status)) return ['ok' => true, 'task' => $had, 'created' => false];

        $a = SalesMetrics::compare($u, $q);
        $s = self::state($u, $a);
        if ($s['proposal'] !== null) {
            $r = ProposalService::apply($u, $s['proposal'], null, $input);
            $t = self::task($q->companyId);
            // سبقه زميلٌ في اللحظة نفسِها: مهمّتُه هي المهمّة
            if ($t !== null && ! hub_is_closed($t->status)) return ['ok' => true, 'task' => $t, 'created' => $r['ok']];

            return ['ok' => false, 'why' => (string) ($r['why'] ?? 'تعذّر فتحُ المهمّة')];
        }
        if ($s['draft'] === null) return ['ok' => false, 'why' => 'لا انخفاضَ في هذه الفترة يُتابَع'];

        return ['ok' => true] + self::write($u, $q->companyId, $s['draft'], $input);
    }

    /** @return array{ok: bool, why?: string} */
    public static function reject(User $u, string $companyId, string $reason): array
    {
        $p = ProposalService::openFor($u, 'companies', $companyId)->first(fn (AiProposal $x) => $x->kind === self::KIND);

        return $p === null ? ['ok' => false, 'why' => 'لا اقتراحَ مفتوحاً'] : ProposalService::reject($u, $p, $reason);
    }

    /** من تُسند إليهم: داخليٌّ نشطٌ يرى المهامّ وهذه الشركة @return array<string, string> */
    public static function assignable(string $companyId): array
    {
        $out = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('name')->orderBy('id')->get() as $x) {
            /** @var User $x */
            if (hub_is_client($x) || ! hub_can($x, 'tasks', 'v')) continue;
            if (($c = hub_company_ids($x)) === null || in_array($companyId, $c, true)) $out[(string) $x->id] = (string) $x->name;
        }

        return $out;
    }

    /** رابطُ الأرقام كما سُئلت: الفترةُ ونوعُها وما تُقارن به @param array<string, string> $d */
    private static function link(string $companyId, array $d, bool $absolute = true): string
    {
        return route('companysales.index', array_filter(['company' => $companyId, 'metric' => $d['metric'] ?? MetricRegistry::CONFIRMED, 'period' => 'custom',
            'from' => $d['from'] ?? '', 'to' => $d['to'] ?? '', 'span' => $d['span'] ?? '', 'compare' => $d['comparison'] ?? '']), $absolute);
    }

    // ── عقدُ الاقتراح ──

    public function canAct(User $u, AiProposal $p): bool
    {
        return self::mayDecide($u, (string) $p->record_id);
    }

    public function summary(AiProposal $p): string
    {
        return 'إنشاء مهمّة: ' . (self::stored($p)['title'] ?? '');
    }

    public function url(AiProposal $p): string
    {
        return self::link((string) $p->record_id, self::stored($p));
    }

    public function stale(AiProposal $p): ?string
    {
        if (! SalesWatch::watched((string) $p->record_id)) return RemovedSource::note((string) $p->record_id) ?? 'أُوقف رصدُ مبيعات هذه الشركة';

        return SalesWatch::episode((string) $p->record_id) === (string) $p->current_value ? null : 'زال الانخفاضُ الذي بُني عليه الاقتراح';
    }

    public function apply(User $u, AiProposal $p, array $input): array
    {
        return ['ok' => true, 'value' => (string) self::write($u, (string) $p->record_id, self::stored($p), $input)['task']->id];
    }

    /** @return array<string, string> */
    private static function stored(AiProposal $p): array
    {
        return array_map('strval', (array) json_decode((string) $p->proposed_value, true));
    }

    /** @return array{task: Task, created: bool} */
    private static function write(User $u, string $companyId, array $draft, array $input): array
    {
        $to = trim((string) ($input['assignee_id'] ?? '')) ?: null;
        if ($to !== null && ! isset(self::assignable($companyId)[$to])) {
            throw ValidationException::withMessages(['assignee_id' => 'هذا الشخص لا يرى مهامَّ هذه الشركة']);
        }
        $title = trim((string) ($input['title'] ?? '')) ?: $draft['title'];
        $link = self::link($companyId, $draft, false);

        return DB::transaction(fn () => Remediation::open(['kind' => 'sales', 'module' => 'fin', 'record' => null, 'key' => SalesWatch::key($companyId),
            'title' => $title, 'name' => $title, 'body' => $draft['body'], 'company_id' => $companyId, 'project_id' => null, 'link' => $link],
            ['assignee_id' => $to, 'due' => trim((string) ($input['due'] ?? '')) ?: $draft['due']], $u));
    }
}
