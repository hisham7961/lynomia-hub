<?php

namespace App\Support\Insights\Strategy;

use App\Models\Decision;
use App\Models\EvidenceLink;
use App\Models\Idea;
use App\Models\Strategy\Goal;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\OpportunityLink;
use App\Models\Strategy\OpportunityPaper;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanVersion;
use App\Models\User;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Weights;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Chances/{ChanceDesk,PaperDesk,WhatAPaperShows}.php
 *
 * الفرصةُ فكرةٌ في `ideas`. ورقةُ جدواها لشركةٍ واحدة ويقرؤها من يقرأ خططَ تلك الشركة، وغيرُه لا يعرف بوجودها.
 * وتصير مبادرةً أو قراراً مرةً واحدة لكلٍّ، والمشروعُ مشروعٌ واحد من أيِّ بابٍ جاء.
 */
final class ChanceDesk
{
    public const AUDIT_ACTION = 'ورقة جدوى';

    /** @param Collection<int, Idea> $ideas @return array<string, OpportunityPaper> آخرُ ورقةٍ يقرؤها هذا الحساب لكلِّ فكرة */
    public static function papers(User $u, Collection $ideas): array
    {
        return OpportunityPaper::query()->whereIn('idea_id', $ideas->pluck('id'))->whereIn('company_id', PlanAccess::companyIds($u))->orderBy('version')->get()->keyBy('idea_id')->all();
    }

    /** فرصٌ كتبت ورقتَها شركةٌ لا يقرؤها هذا الحساب: لا يُعرض له دليلُها ولا يُعدّ @param Collection<int, Idea> $ideas @return array<string, true> */
    private static function elsewhere(User $u, Collection $ideas): array
    {
        return array_fill_keys(OpportunityPaper::query()->whereIn('idea_id', $ideas->pluck('id'))->whereNotIn('company_id', PlanAccess::companyIds($u))->distinct()->pluck('idea_id')->all(), true);
    }

    /** @param Collection<int, Idea> $ideas @return array<string, array<string, mixed>> الدرجاتُ بمعرّف الفكرة */
    public static function scores(User $u, Collection $ideas): array
    {
        $by = Weights::inForce(ChanceScore::MODEL);
        $papers = self::papers($u, $ideas);
        $planned = self::planned(array_filter(array_map(fn ($p) => $p->objective_id, $papers)));
        $links = EvidenceLink::where('module', 'ideas')->whereIn('record_id', $ideas->pluck('id'))->whereNull('withdrawn_at')->orderBy('created_at')->orderBy('id')->get();
        $strength = Evidence::strengths($links);
        $none = Evidence::strength(new Collection(), new Collection());
        $not = self::elsewhere($u, $ideas);
        $out = [];
        foreach ($ideas as $i) {
            $p = $papers[$i->id] ?? null;
            $out[$i->id] = ChanceScore::of($u, $i, $p, isset($not[$i->id]) ? $none : $strength[$i->id] ?? $none, $by, isset($planned[$p?->company_id . ':' . $p?->objective_id]));
        }

        return $out;
    }

    /** أهدافٌ في خططٍ نافذة @param array<string, string> $objectives @return array<string, true> `شركة:هدف` */
    private static function planned(array $objectives): array
    {
        if ($objectives === []) return [];
        $rows = Goal::query()->join('strategic_plan_versions as v', 'v.id', '=', 'strategic_goals.version_id')->join('strategic_plans as p', 'p.id', '=', 'v.plan_id')
            ->where('v.state', 'in_force')->where('p.state', 'in_force')->whereIn('strategic_goals.objective_id', $objectives)->get(['p.company_id', 'strategic_goals.objective_id']);

        return $rows->mapWithKeys(fn ($r) => [$r->company_id . ':' . $r->objective_id => true])->all();
    }

    /** ما تعرضه صفحةُ الفكرة، أو null إن لم تكن القدرةُ لهذا القارئ @return array<string, mixed>|null */
    public static function page(User $u, Idea $i): ?array
    {
        $companies = PlanAccess::companies($u);
        if ($companies === [] || ! hub_can($u, 'ideas', 'v')) return null;
        $p = self::papers($u, collect([$i]))[$i->id] ?? null;
        $money = PlanAccess::seesMoney($u);
        $links = OpportunityLink::query()->where('idea_id', $i->id)->get()->keyBy('kind');

        return ['companies' => $companies, 'paper' => $p, 'money' => $money, 'score' => self::scores($u, collect([$i]))[$i->id], 'gaps' => $p === null ? [] : self::gaps($p, $i),
            'evidence' => $p === null ? null : Evidence::read($u, 'ideas', (string) $i->id), 'mayWrite' => self::mayWrite($u, $i, $p),
            'goal' => $p?->objective_id === null || hub_field_mode($u, 'okrs', 'title') === 'hide' ? null : hub_read('okrs', $u)?->where('id', $p->objective_id)->value('title'),
            'initiative' => self::initiative($u, $links['initiative'] ?? null), 'decision' => self::decision($u, $links['decision'] ?? null), 'project' => $i->project_id !== null, 'mayDecide' => ! isset($links['decision']) && hub_can($u, 'decisions', 'a') && ! hub_needs_approval($u, 'decisions', 'a'), 'was' => self::was($u, $links), 'versions' => $p->version ?? 0];
    }

    /** ما لا نعرفه بعد @return list<string> */
    public static function gaps(OpportunityPaper $p, Idea $i): array
    {
        return array_values(array_filter([
            $p->gain_low === null || $p->cost_high === null ? 'ما الذي يدرّه وما الذي يكلّفه؟' : (blank($p->figures_from) ? 'من أين جاء رقما الدخل والكلفة؟' : null),
            $p->serves === null ? 'أيَّ هدفٍ يخدم؟' : null,
            blank($p->risk) ? 'ما أشدُّ ما قد يُفشله؟' : null,
            blank($p->known) ? 'ما الذي نعرفه عنها؟' : null,
            filled($p->unknown) && blank($p->find_out) ? 'كيف نعرف ما لا نعرفه؟' : null,
            EvidenceLink::where('module', 'ideas')->where('record_id', $i->id)->where('role', 'supports')->whereNull('withdrawn_at')->doesntExist() ? 'ما الدليلُ عليها؟' : null,
        ]));
    }

    public static function mayWrite(?User $u, Idea $i, ?OpportunityPaper $p): bool
    {
        return $u !== null && hub_can($u, 'ideas', 'e') && ($p === null ? PlanAccess::companyIds($u) !== [] : PlanAccess::mayRead($u, (string) $p->company_id));
    }

    /** دليلُ الفرصة يُسند بعد ورقتها، فالورقةُ تقول لأيِّ شركةٍ هو @param array<string, mixed> $in */
    public static function attach(User $u, Idea $i, array $in): void
    {
        Evidence::attach($u, 'ideas', $i, $in, (string) self::mustWrite($u, $i)->company_id);
    }

    public static function mustWrite(User $u, Idea $i): OpportunityPaper
    {
        abort_unless(hub_can($u, 'ideas', 'e'), 403, 'الدليلُ لمن يعدّل الأفكار');
        $p = self::papers($u, collect([$i]))[$i->id] ?? null;
        if ($p === null) throw ValidationException::withMessages(['idea' => 'اكتب ورقةَ الجدوى أولاً.']);

        return $p;
    }

    /** نسخةٌ جديدة من الورقة @param array<string, mixed> $in */
    public static function write(User $u, string $ideaId, string $companyId, array $in): OpportunityPaper
    {
        abort_unless(hub_can($u, 'ideas', 'e') && PlanAccess::mayRead($u, $companyId), 403, 'ورقةُ الجدوى لمن يعدّل الأفكار ويقرأ خططَ الشركة');

        return DB::transaction(function () use ($u, $ideaId, $companyId, $in) {
            $i = self::idea($u, $ideaId);
            $last = OpportunityPaper::query()->where('idea_id', $i->id)->latest('version')->first();
            $home = self::home($i);
            // شركةٌ أخرى كتبت ورقتَها أو الفكرةُ في مشروعها: يُرفض بلا أن يُقال لماذا
            if (($last !== null && (string) $last->company_id !== $companyId) || ($home !== null && $home !== $companyId)) {
                throw ValidationException::withMessages(['company_id' => 'لا تُكتب ورقةٌ لهذه الفرصة في هذه الشركة.']);
            }
            if (($in['serves'] ?? null) === 'goal') {
                if (! hub_read('okrs', $u)?->where('company_id', $companyId)->where('id', $in['objective_id'] ?? '')->exists()) throw ValidationException::withMessages(['objective_id' => 'اختر هدفاً من أهداف هذه الشركة.']);
            } else {
                $in['objective_id'] = null;
            }
            // من لا يرى الأرقامَ لا يمحوها بحفظ بقيّة الورقة
            if (! PlanAccess::seesMoney($u)) $in = ($last?->only(['gain_low', 'cost_high', 'currency', 'figures_from']) ?? []) + array_diff_key($in, array_flip(['gain_low', 'cost_high', 'currency', 'figures_from']));
            $p = OpportunityPaper::query()->create(['idea_id' => $i->id, 'company_id' => $companyId, 'version' => ($last->version ?? 0) + 1, 'written_by' => $u->id] + $in);
            self::log($i, "النسخة {$p->version}", $companyId);

            return $p;
        });
    }

    /** مبادرةٌ في مسودة الخطة. الخطةُ تُقفل قبل أيِّ قراءة، فلا تدخل مبادرةٌ في نسخةٍ اعتُمدت للتوّ */
    public static function toInitiative(User $u, string $ideaId, string $planId): Plan
    {
        return PlanDesk::locked(PlanAccess::plan($u, $planId), function (Plan $plan) use ($u, $ideaId) {
            [$i, $p] = self::ready($u, $ideaId);
            if ((string) $plan->company_id !== (string) $p->company_id) throw ValidationException::withMessages(['plan_id' => 'اختر خطةً لشركة الورقة.']);
            if (self::isInitiative((string) $i->id)) throw ValidationException::withMessages(['plan_id' => 'صارت هذه الفرصةُ مبادرةً من قبل.']);
            $goals = $p->objective_id === null ? [] : PlanDesk::latest($plan)->goals()->where('objective_id', $p->objective_id)->pluck('key')->all();
            $one = PlanDesk::save($u, $plan, 'initiatives', null, ['name' => Str::limit((string) $i->title, 200, ''), 'what' => $i->idea, 'goals' => $goals, 'budget' => $p->cost_high, 'currency' => $p->cost_high === null ? null : $p->currency]);
            OpportunityLink::query()->create(['idea_id' => $i->id, 'kind' => 'initiative', 'plan_id' => $plan->id, 'target_id' => $one->key, 'made_by' => $u->id, 'score' => self::kept($i, $p)]);
            if ($i->project_id !== null && hub_read('projects', $u)?->where('company_id', $plan->company_id)->where('id', $i->project_id)->exists()) PlanDesk::link($u, $plan, $one->key, (string) $i->project_id);
            self::log($i, 'صارت مبادرة', (string) $p->company_id);

            return $plan;
        });
    }

    /** الدرجةُ يومَ رُقّيت، كاملةً لا كما يراها من رقّاها: ورقةٌ أو أوزانٌ تتغيّر بعدها لا تبدّل ما بُني عليه القرار @return array<string, mixed> */
    private static function kept(Idea $i, OpportunityPaper $p): array
    {
        $s = self::scores(PlanReader::user((string) $p->company_id), collect([$i]))[$i->id];

        return ['paper' => $p->version, 'on' => today()->toDateString(), 'parts' => array_map(fn ($x) => array_intersect_key($x, ['weight' => 1, 'value' => 1, 'adds' => 1]), $s['parts'])] + array_intersect_key($s, ['score' => 1, 'coverage' => 1, 'version' => 1]);
    }

    public static function toDecision(User $u, string $ideaId): Decision
    {
        abort_unless(hub_can($u, 'decisions', 'a') && ! hub_needs_approval($u, 'decisions', 'a'), 403, 'القرارُ لمن يضيف في سجل القرارات');

        return DB::transaction(function () use ($u, $ideaId) {
            [$i, $p] = self::ready($u, $ideaId);
            if (OpportunityLink::query()->where('idea_id', $i->id)->where('kind', 'decision')->exists()) throw ValidationException::withMessages(['idea' => 'لهذه الفرصة قرارٌ مسجّل.']);
            $d = Decision::create(['title' => Str::limit((string) $i->title, 300, ''), 'reason' => $i->problem, 'owner_id' => $u->id, 'date' => today()->toDateString(), 'company_id' => $p->company_id, 'project_id' => $i->project_id, 'status' => 'لم يبدأ']);
            OpportunityLink::query()->create(['idea_id' => $i->id, 'kind' => 'decision', 'target_id' => $d->id, 'made_by' => $u->id, 'score' => self::kept($i, $p)]);
            self::log($i, 'صارت قراراً', (string) $p->company_id);

            return $d;
        });
    }

    /** أصارت مبادرةً؟ مشروعُها يُنشأ منها إذاً لا من صفحة الأفكار */
    public static function isInitiative(string $ideaId): bool
    {
        return OpportunityLink::query()->where('idea_id', $ideaId)->where('kind', 'initiative')->exists();
    }

    /** @return array{0: Idea, 1: OpportunityPaper} */
    private static function ready(User $u, string $ideaId): array
    {
        $i = self::idea($u, $ideaId);
        $p = self::mustWrite($u, $i);
        if ($gaps = self::gaps($p, $i)) throw ValidationException::withMessages(['idea' => 'قبل الترقية: ' . implode(' ', $gaps)]);

        return [$i, $p];
    }

    private static function idea(User $u, string $id): Idea
    {
        return hub_scope(Idea::query(), 'ideas', $u)->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private static function home(Idea $i): ?string
    {
        return $i->project_id === null ? null : (DB::table('projects')->where('id', $i->project_id)->value('company_id') ?: null);
    }

    /** الدرجاتُ يومَ رُقّيت، لمن يقرأ خططَ الشركة ولم يُحجب عنه شيءٌ ممّا فيها @param Collection<string, OpportunityLink> $links @return array<string, array<string, mixed>> بنوع ما صارت إليه */
    private static function was(User $u, Collection $links): array
    {
        foreach (['impact', 'confidence', 'ease'] as $f) if (hub_field_mode($u, 'ideas', $f) === 'hide') return [];

        return $links->map(fn (OpportunityLink $l) => $l->score)->filter()->all();
    }

    /** @return array{name: string, url: string}|null */
    private static function initiative(User $u, ?OpportunityLink $l): ?array
    {
        if ($l === null || ! ($plan = Plan::query()->find($l->plan_id)) || ! PlanAccess::mayRead($u, (string) $plan->company_id)) return null;

        return ['name' => $plan->name, 'url' => route('strategy.show', $plan->id)];
    }

    /** @return array{name: string, url: string}|null */
    private static function decision(User $u, ?OpportunityLink $l): ?array
    {
        $title = $l === null ? null : hub_read('decisions', $u)?->where('id', $l->target_id)->value('title');

        return $title === null ? null : ['name' => hub_field_mode($u, 'decisions', 'title') === 'hide' ? 'قرار' : $title, 'url' => route('m.show', ['decisions', $l->target_id])];
    }

    /** خططٌ فيها مسودةٌ تُكتب @return array<string, string> */
    public static function drafts(User $u, string $companyId): array
    {
        return ! PlanAccess::mayWrite($u, $companyId) ? [] : Plan::query()->where('company_id', $companyId)->whereIn('id', PlanVersion::query()->where('state', 'draft')->select('plan_id'))->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
    }

    private static function log(Idea $i, string $what, string $companyId): void
    {
        // عند الشركة لا على الفكرة: الفكرةُ يقرؤها الجميع، ووجودُ ورقةٍ لها عند شركةٍ لا يعرفه غيرُ أهلها
        hub_audit(self::AUDIT_ACTION, 'okrs', null, "{$what}: {$i->title}", ['company_id' => $companyId]);
    }
}
