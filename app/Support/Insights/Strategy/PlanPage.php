<?php

namespace App\Support\Insights\Strategy;

use App\Models\Project;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\InitiativeProject;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\Strategy\PlanVersion;
use App\Models\Strategy\Point;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** قارئُ الخطة الواحد: الشاشةُ والجوالُ و«اسأل Hub» يقرؤون منه، فلا يختلف جوابٌ عن جواب */
final class PlanPage
{
    public const VERSION = ['draft' => 'مسودة', 'waiting' => 'تنتظر الاعتماد', 'in_force' => 'نافذة', 'replaced' => 'حلّت محلها نسخة أحدث', 'cancelled' => 'أُلغيت'];

    public const PLAN = ['draft' => 'لم تُعتمد بعد', 'in_force' => 'نافذة', 'ended' => 'انتهت'];

    /** خططُ شركات هذا القارئ، النافذةُ أولاً @return Collection<int, Plan> */
    public static function plans(User $u, ?string $companyId = null): Collection
    {
        $in = PlanAccess::companyIds($u, $companyId === null ? null : [$companyId]);
        if ($in === []) return collect();

        return Plan::query()->whereIn('company_id', $in)->orderByRaw("case state when 'in_force' then 0 when 'draft' then 1 else 2 end")->orderByDesc('created_at')->orderBy('id')->get();
    }

    /**
     * أين نحن من الخطة الآن. النافذةُ إن وُجدت، وإلا فآخرُ مسودة ويُقال إنها مسودة.
     *
     * @param  ?Collection<int, PlanReview>  $reviews  مراجعاتٌ تُقرأ جملُها معها، فالحقوقُ تُقرأ مرةً لها كلِّها
     * @return array{version: PlanVersion, lines: list<array<string, mixed>>, sentence: string, counts: array<string, int>, gone: int, as_of: string, said: array<string, string>}
     */
    public static function now(User $u, Plan $p, ?Collection $reviews = null): array
    {
        $v = PlanDesk::inForce($p) ?? PlanDesk::latest($p);
        $v->setRelation('plan', $p)->load(array_keys(PlanDesk::PARTS));
        $was = $reviews?->mapWithKeys(fn (PlanReview $r) => [(string) $r->id => $r->lines])->all() ?? [];
        $sets = PlanView::many($u, (string) $p->company_id, [PlanStanding::of($v), ...array_values($was)]);
        $lines = array_shift($sets);

        return ['said' => array_combine(array_keys($was), array_map(PlanView::sentence(...), $sets)), 'version' => $v, 'lines' => $lines, 'sentence' => PlanView::sentence($lines), 'counts' => PlanView::counts($lines), 'gone' => PlanStanding::gone($v->starts_on, $v->ends_on, today()), 'as_of' => today()->toDateString()];
    }

    /**
     * النسخُ الأحدثُ أولاً، وما يُفتح منها وما له فرقٌ عمّا قبله.
     *
     * @return list<array{version: int, state: string, state_label: string, from: string, to: string, base_version: ?int, because: ?string, decided_on: ?string, cancelled_why: ?string, can_open: bool, has_difference: bool}>
     */
    public static function versions(Plan $p): array
    {
        return $p->versions()->get()->reverse()->map(fn (PlanVersion $v) => self::cover($v) + ['can_open' => $v->state !== 'draft', 'has_difference' => $v->base_version !== null && $v->state !== 'cancelled'])->values()->all();
    }

    /** غلافُ نسخة: حالُها ومدتُها ولماذا كُتبت، ومتى اعتُمدت أو لماذا أُلغيت @return array<string, mixed> */
    public static function cover(PlanVersion $v): array
    {
        return ['version' => $v->version, 'state' => $v->state, 'state_label' => self::VERSION[$v->state], 'from' => $v->starts_on->toDateString(), 'to' => $v->ends_on->toDateString(), 'base_version' => $v->base_version, 'because' => $v->because,
            'decided_on' => in_array($v->state, ['in_force', 'replaced'], true) ? $v->decided_at?->toDateString() : null, 'cancelled_why' => $v->state === 'cancelled' ? $v->decided_note : null];
    }

    /** متى تُراجَع؟ @return array{on: ?string, late: bool} */
    public static function due(Plan $p, ?PlanReview $last): array
    {
        $on = $p->state === 'in_force' ? $last?->next_on?->toDateString() : null;

        return ['on' => $on, 'late' => $on !== null && $on <= today()->toDateString()];
    }

    /** خططٌ هو صاحبُها ويكتبها، وموعدُ مراجعتها حتى هذا اليوم @return list<array{id: string, name: string, on: string}> */
    public static function toReview(User $u, string $until): array
    {
        if (! hub_can($u, 'okrs', 'e') || ($companies = PlanAccess::companyIds($u)) === []) return [];
        $q = Plan::query()->where('state', 'in_force');
        $q->whereIn('company_id', $companies)->whereIn('id', PlanVersion::query()->where('state', 'in_force')->where('owner_id', $u->id)->select('plan_id'))->orderBy('id');
        $mine = $q->get();
        $reviews = PlanReview::query();
        $reviews->whereIn('plan_id', $mine->pluck('id'))->orderBy('on_day');
        $last = $reviews->get(['id', 'plan_id', 'on_day', 'next_on'])->keyBy('plan_id');
        $out = [];
        foreach ($mine as $p) if (($on = self::due($p, $last->get($p->id))['on']) !== null && $on <= $until) $out[] = ['id' => (string) $p->id, 'name' => $p->name, 'on' => $on];

        return $out;
    }

    /** مراجعةٌ كما كانت، بحقِّ من يقرؤها الآن @return array{lines: list<array<string, mixed>>, sentence: string, moved: array<string, array<string, mixed>>} */
    public static function review(User $u, Plan $p, PlanReview $r): array
    {
        $was = PlanReview::query()->where('plan_id', $p->id)->whereDate('on_day', '<', $r->on_day->toDateString())->latest('on_day')->first();
        [$lines, $before] = PlanView::many($u, (string) $p->company_id, [$r->lines, $was->lines ?? []]);

        return ['lines' => $lines, 'sentence' => PlanView::sentence($lines), 'moved' => PlanReviewing::moved($lines, $before)];
    }

    /** قرارُ المراجعة لمن يقرؤه @return array{id: string, title: string, status: ?string, url: string}|null */
    public static function decision(User $u, PlanReview $r): ?array
    {
        $d = $r->decision_id === null ? null : hub_read('decisions', $u)?->find($r->decision_id, ['id', 'title', 'status']);

        return $d === null ? null : ['id' => (string) $d->id, 'title' => hub_field_mode($u, 'decisions', 'title') === 'hide' ? 'قرار' : (string) $d->title,
            'status' => hub_field_mode($u, 'decisions', 'status') === 'hide' ? null : $d->status, 'url' => route('m.show', ['decisions', $d->id])];
    }

    /** أحُذف قرارُها بعد أن سُجّل؟ يُقال لمن كان يقرؤه وحدَه. ولغيره هو قرارٌ لا يظهر له، حُذف أو لم يُحذف. وما مُحي صفُّه لا يُعرف لمن كان، فلا يقوله إلا المالك */
    public static function decisionGone(User $u, PlanReview $r): bool
    {
        if ($r->decision_id === null || DB::table('decisions')->where('id', $r->decision_id)->whereNull('deleted_at')->exists()) return false;

        return hub_is_owner($u) || (hub_can($u, 'decisions', 'v') && hub_scope(DB::table('decisions')->where('id', $r->decision_id), 'decisions', $u)->exists());
    }

    /**
     * التحليلُ مرتّباً بمواضعه، وكلُّ بندٍ بمقام دليله.
     *
     * @return array{groups: array<string, array<string, list<array<string, mixed>>>>, suggested: list<array<string, mixed>>, proven: int, all: int}
     */
    public static function analysis(User $u, PlanVersion $v): array
    {
        $points = $v->points;
        $at = PointEvidence::all($u, $points->toBase());
        $out = ['groups' => [], 'suggested' => [], 'proven' => 0, 'all' => 0];
        foreach (PlanDesk::PLACES as $kind => $places) foreach (array_keys($places) as $place) $out['groups'][$kind][$place] = [];
        /** @var Point $p */
        foreach ($points as $p) {
            $one = ['key' => $p->key, 'kind' => $p->kind, 'place' => $p->place, 'text' => $p->text, 'by_ai' => $p->by_ai] + $at[$p->key];
            if ($p->suggested) {
                $out['suggested'][] = $one;
                continue;
            }
            $out['groups'][$p->kind][$p->place][] = $one;
            $out['all']++;
            $out['proven'] += (int) $one['proven'];
        }

        return $out;
    }

    /**
     * مشاريعُ المبادرات وطلباتُها. ما لا يقرأ هذا الحسابُ مشروعَه يُقال إن لها مشروعاً، بلا اسمه.
     *
     * @return array<string, array{state: string, may: bool, no: ?string, note: ?string}>
     */
    public static function projects(User $u, Plan $p): array
    {
        $all = InitiativeProject::query()->where('plan_id', $p->id)->get();
        $there = array_flip(Project::whereIn('id', $all->where('state', 'linked')->pluck('project_id'))->pluck('id')->all());

        return $all->mapWithKeys(fn (InitiativeProject $x) => [$x->initiative_key => ['state' => $x->state === 'linked' && ! isset($there[$x->project_id]) ? 'gone' : $x->state,
            'may' => $may = $x->state === 'asked' && $p->state === 'in_force' && PlanDesk::mayCreateProject($u, $p, $x), 'no' => $may ? PlanDesk::whyNotCreate($u, $x) : null, 'note' => $x->note]])->all();
    }

    /** ميزانيةُ المبادرة لمن يرى ميزانيات المشاريع @return array<string, string> بمفتاح المبادرة */
    public static function budgets(User $u, PlanVersion $v): array
    {
        if (! PlanAccess::seesMoney($u)) return [];

        return $v->initiatives->whereNotNull('budget')->mapWithKeys(fn (Initiative $i) => [$i->key => \App\Support\Money\Money::group((string) PlanStanding::plain($i->budget)) . ' ' . (PlanDesk::CURRENCIES[$i->currency] ?? '')])->all();
    }
}
