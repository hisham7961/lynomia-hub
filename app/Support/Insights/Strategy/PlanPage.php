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

/** قارئُ الخطة الواحد: الشاشةُ والجوالُ و«اسأل Hub» يقرؤون منه، فلا يختلف جوابٌ عن جواب */
final class PlanPage
{
    public const VERSION = ['draft' => 'مسودة', 'waiting' => 'تنتظر الاعتماد', 'in_force' => 'نافذة', 'replaced' => 'حلّت محلها نسخة أحدث'];

    public const PLAN = ['draft' => 'لم تُعتمد بعد', 'in_force' => 'نافذة', 'ended' => 'انتهت'];

    /** خططُ شركات هذا القارئ، النافذةُ أولاً @return Collection<int, Plan> */
    public static function plans(User $u, ?string $companyId = null): Collection
    {
        return Plan::query()->whereIn('company_id', PlanAccess::companyIds($u, $companyId === null ? null : [$companyId]))->orderByRaw("case state when 'in_force' then 0 when 'draft' then 1 else 2 end")->orderByDesc('created_at')->orderBy('id')->get();
    }

    /**
     * أين نحن من الخطة الآن. النافذةُ إن وُجدت، وإلا فآخرُ مسودة ويُقال إنها مسودة.
     *
     * @return array{version: PlanVersion, lines: list<array<string, mixed>>, sentence: string, counts: array<string, int>, gone: int, as_of: string}
     */
    public static function now(User $u, Plan $p): array
    {
        $v = PlanDesk::inForce($p) ?? PlanDesk::latest($p);
        $lines = PlanView::lines($u, (string) $p->company_id, PlanStanding::of($v));

        return ['version' => $v, 'lines' => $lines, 'sentence' => PlanView::sentence($lines), 'counts' => PlanView::counts($lines), 'gone' => PlanStanding::gone($v->starts_on, $v->ends_on, today()), 'as_of' => today()->toDateString()];
    }

    /** متى تُراجَع؟ @return array{on: ?string, late: bool} */
    public static function due(Plan $p, ?PlanReview $last): array
    {
        $on = $p->state === 'in_force' ? $last?->next_on?->toDateString() : null;

        return ['on' => $on, 'late' => $on !== null && $on <= today()->toDateString()];
    }

    /** مراجعةٌ كما كانت، بحقِّ من يقرؤها الآن @return array{lines: list<array<string, mixed>>, sentence: string, moved: array<string, array<string, mixed>>} */
    public static function review(User $u, Plan $p, PlanReview $r): array
    {
        $lines = PlanView::lines($u, (string) $p->company_id, $r->lines);
        $was = PlanReview::query()->where('plan_id', $p->id)->whereDate('on_day', '<', $r->on_day->toDateString())->orderByDesc('on_day')->first();

        return ['lines' => $lines, 'sentence' => PlanView::sentence($lines), 'moved' => $was === null ? [] : PlanReviewing::moved($lines, PlanView::lines($u, (string) $p->company_id, $was->lines))];
    }

    /** قرارُ المراجعة لمن يقرؤه @return array{id: string, title: string, status: ?string, url: string}|null */
    public static function decision(User $u, PlanReview $r): ?array
    {
        $d = $r->decision_id === null ? null : hub_read('decisions', $u)?->where('id', $r->decision_id)->first(['id', 'title', 'status']);

        return $d === null ? null : ['id' => (string) $d->id, 'title' => hub_field_mode($u, 'decisions', 'title') === 'hide' ? 'قرار' : (string) $d->title,
            'status' => hub_field_mode($u, 'decisions', 'status') === 'hide' ? null : $d->status, 'url' => route('m.show', ['decisions', $d->id])];
    }

    /**
     * التحليلُ مرتّباً بمواضعه، وكلُّ بندٍ بمقام دليله.
     *
     * @return array{groups: array<string, array<string, list<array<string, mixed>>>>, suggested: list<array<string, mixed>>, proven: int, all: int}
     */
    public static function analysis(User $u, PlanVersion $v): array
    {
        $points = $v->points()->get();
        $at = PointEvidence::standing($points);
        $out = ['groups' => [], 'suggested' => [], 'proven' => 0, 'all' => 0];
        foreach (PlanDesk::PLACES as $kind => $places) foreach (array_keys($places) as $place) $out['groups'][$kind][$place] = [];
        /** @var Point $p */
        foreach ($points as $p) {
            $one = ['key' => $p->key, 'kind' => $p->kind, 'place' => $p->place, 'text' => $p->text, 'by_ai' => $p->by_ai, 'evidence' => PointEvidence::read($u, $p->key)] + $at[$p->key];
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
     * @return array<string, array{state: string, may: bool, note: ?string}>
     */
    public static function projects(User $u, Plan $p): array
    {
        return InitiativeProject::query()->where('plan_id', $p->id)->get()->mapWithKeys(fn (InitiativeProject $x) => [$x->initiative_key => [
            'state' => $x->state === 'linked' && ! Project::whereKey($x->project_id)->exists() ? 'gone' : $x->state, 'may' => $x->state === 'asked' && PlanDesk::mayCreateProject($u, $p, $x), 'note' => $x->note]])->all();
    }

    /** ميزانيةُ المبادرة لمن يرى ميزانيات المشاريع @return array<string, string> بمفتاح المبادرة */
    public static function budgets(User $u, PlanVersion $v): array
    {
        if (! PlanAccess::seesMoney($u)) return [];

        return $v->initiatives()->get()->whereNotNull('budget')->mapWithKeys(fn (Initiative $i) => [$i->key => \App\Support\Money\Money::group((string) PlanStanding::plain($i->budget)) . ' ' . (PlanDesk::CURRENCIES[$i->currency] ?? '')])->all();
    }
}
