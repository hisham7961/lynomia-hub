<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\StrategyController;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanDifference;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** الخطةُ على الجوال: قراءةُ أين نحن منها ومراجعاتها ونسخها وفروقها، وتسجيلُ مراجعة. الكتابةُ والاعتمادُ في الويب */
class MobileStrategyController extends MobileWorkflowController
{
    private function deny(Request $r): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return self::access($r->user())['plans'] ? null : Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
    }

    /** `GET ops/plans?company=` */
    public function plans(Request $r): Response
    {
        if ($deny = $this->deny($r)) return $deny;
        /** @var User $u */
        $u = $r->user();
        $companies = PlanAccess::companies($u);
        $asked = hub_str($r->query('company'));
        if ($asked !== '' && ! isset($companies[$asked])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك');

        return $this->ok(['companies' => array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => $n], array_keys($companies), $companies),
            'items' => PlanPage::plans($u, $asked ?: null)->take(20)->map(fn (Plan $p) => self::head($u, $p, $companies))->values()->all()]);
    }

    /** `GET ops/plans/{id}` */
    public function plan(Request $r, string $id): Response
    {
        if ($deny = $this->deny($r)) return $deny;
        /** @var User $u */
        $u = $r->user();
        $p = $this->found($u, $id);

        return $p === null ? $this->missing() : $this->ok($this->whole($u, $p));
    }

    /** `GET ops/plans/{id}/reviews/{rid}` */
    public function review(Request $r, string $id, string $rid): Response
    {
        if ($deny = $this->deny($r)) return $deny;
        /** @var User $u */
        $u = $r->user();
        $one = $this->found($u, $id)?->reviews()->find($rid);
        if (! $one instanceof PlanReview) return $this->missing();
        $x = PlanPage::review($u, $this->found($u, $id), $one);
        $d = PlanPage::decision($u, $one);
        $gone = PlanPage::decisionGone($u, $one);

        return $this->ok(['id' => (string) $one->id, 'plan_id' => (string) $one->plan_id, 'day' => $one->on_day->toDateString(), 'sentence' => $x['sentence'], 'note' => $one->note, 'next_on' => $one->next_on?->toDateString(),
            'lines' => self::lines($x['lines']), 'decision' => $d === null ? null : array_diff_key($d, ['url' => 1]), 'decision_hidden' => $d === null && ! $gone && $one->decision_id !== null, 'decision_gone' => $gone]);
    }

    /** `GET ops/plans/{id}/versions/{number}` — نسخةٌ كاملةً كما كُتبت، بحجب شاشتها. والرقمُ من `versions[].version` */
    public function version(Request $r, string $id, string $number): Response
    {
        if ($deny = $this->deny($r)) return $deny;
        /** @var User $u */
        $u = $r->user();
        $p = $this->found($u, $id);
        $v = $p === null ? null : PlanDesk::version($p, (int) $number);
        if ($p === null || $v === null) return $this->missing();
        $parts = PlanDifference::whole($u, $v);

        return $this->ok(['plan_id' => (string) $p->id, 'name' => $p->name] + PlanPage::cover($v) + ['owner' => $v->owner?->name, 'aim' => $v->aim, 'trade_off' => $v->trade_off,
            'parts' => array_map(fn (string $title, array $items) => ['title' => $title, 'items' => $items], array_keys($parts), $parts), 'analysis' => self::points(PlanPage::analysis($u, $v))]);
    }

    /** `GET ops/plans/{id}/difference?to=&from=` — الأحدثُ وما بُنيت عليه ما لم تُسمَّيا */
    public function difference(Request $r, string $id): Response
    {
        if ($deny = $this->deny($r)) return $deny;
        /** @var User $u */
        $u = $r->user();
        $p = $this->found($u, $id);
        $of = $p === null ? null : PlanDifference::pair($p, $r->has('to') ? $r->integer('to') : null, $r->has('from') ? $r->integer('from') : null);
        if ($p === null || $of === null) return $this->missing();
        $d = PlanDifference::between($u, $of['from'], $of['to']);

        return $this->ok(['plan_id' => (string) $p->id, 'name' => $p->name, 'from' => PlanPage::cover($of['from']), 'to' => PlanPage::cover($of['to']), 'because' => $of['to']->because, 'trade_off' => $of['to']->trade_off, 'eased' => $d['eased'],
            'rows' => array_map(fn (array $x) => ['part' => $x['part'], 'how' => $x['how'], 'how_label' => PlanDifference::HOW[$x['how']], 'name' => $x['name'], 'fields' => $x['fields']], $d['rows'])]);
    }

    /** `POST ops/plans/{id}/reviews` — والإعادةُ على شبكةٍ ضعيفةٍ تعيد الجوابَ نفسَه */
    public function take(Request $r, string $id): Response
    {
        if ($deny = $this->deny($r)) return $deny;
        /** @var User $u */
        $u = $r->user();
        $p = $this->found($u, $id);
        if ($p === null) return $this->missing();
        if (! PlanAccess::mayWrite($u, (string) $p->company_id)) return Api::error(Api::FORBIDDEN, 403, 'المراجعةُ لمن يعدّل الأهداف في هذه الشركة');

        return $this->idempotent($r, function () use ($r, $u, $p): Response {
            $in = $r->validate(StrategyController::REVIEW, StrategyController::WORDS, StrategyController::NAMES);
            $one = PlanReviewing::take($u, $p, $in['why'] ?? [], $in['note'] ?? null, $in['next_on'] ?? null);

            return $this->ok(['review_id' => (string) $one->id] + $this->whole($u, $p), 201);
        });
    }

    /** @return array{plans: bool} */
    public static function access($u): array
    {
        return ['plans' => $u instanceof User && PlanAccess::companyIds($u) !== []];
    }

    /** @return array<string, mixed> */
    private function whole(User $u, Plan $p): array
    {
        $reviews = $p->reviews()->limit(12)->get();
        $now = PlanPage::now($u, $p, $reviews);
        $may = PlanAccess::mayWrite($u, (string) $p->company_id) && $p->state === 'in_force' && ! $reviews->get(0)?->on_day->isToday();

        return self::head($u, $p, PlanAccess::companies($u), $now) + ['aim' => $now['version']->aim, 'owner' => $now['version']->owner?->name, 'lines' => self::lines($now['lines']), 'analysis' => self::points(PlanPage::analysis($u, $now['version'])),
            'review' => ['may' => $may, 'asks' => $may ? array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => $n], array_keys($q = PlanReviewing::asks($now['lines'])), $q) : [], 'due_on' => ($due = PlanPage::due($p, $reviews->get(0)))['on'], 'late' => $due['late']],
            'reviews' => $reviews->map(fn (PlanReview $x) => ['id' => (string) $x->id, 'day' => $x->on_day->toDateString(), 'sentence' => $now['said'][(string) $x->id] ?? null])->all(), 'versions' => PlanPage::versions($p)];
    }

    /** @param array<string, mixed> $analysis @return list<array<string, mixed>> */
    private static function points(array $analysis): array
    {
        $out = [];
        foreach ($analysis['groups'] as $kind => $places) foreach ($places as $place => $items) foreach ($items as $x) {
            $out[] = ['key' => $x['key'], 'kind' => $kind, 'place' => $place, 'place_label' => PlanDesk::PLACES[$kind][$place], 'text' => $x['text'], 'standing' => $x['label'], 'proven' => $x['proven']];
        }

        return $out;
    }

    /** @param array<string, string> $companies @param array<string, mixed>|null $now @return array<string, mixed> */
    private static function head(User $u, Plan $p, array $companies, ?array $now = null): array
    {
        $now ??= PlanPage::now($u, $p);
        $v = $now['version'];

        return ['id' => (string) $p->id, 'name' => $p->name, 'company_id' => (string) $p->company_id, 'company' => $companies[$p->company_id] ?? null, 'state' => $p->state, 'state_label' => PlanPage::PLAN[$p->state], 'ended_why' => $p->state === 'ended' ? $p->ended_why : null,
            'version' => $v->version, 'version_state' => $v->state, 'from' => $v->starts_on->toDateString(), 'to' => $v->ends_on->toDateString(), 'gone_pct' => $now['gone'], 'sentence' => $now['sentence'],
            'counts' => array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => PlanStanding::STATES[$k], 'count' => $n], array_keys($now['counts']), $now['counts']), 'as_of' => $now['as_of']];
    }

    /** @param list<array<string, mixed>> $lines @return list<array<string, mixed>> */
    private static function lines(array $lines): array
    {
        $keep = array_flip(['kind', 'key', 'name', 'module', 'record_id', 'record_name', 'record_status', 'state', 'why', 'value', 'target', 'unit', 'pct', 'expected', 'from', 'due', 'as_of', 'period', 'source', 'person', 'notes', 'said']);
        $part = array_flip(['id', 'name', 'value', 'start', 'target', 'unit', 'weight', 'pct', 'counted', 'by_hand', 'as_of', 'why']);

        return array_map(fn (array $l) => ['kind_label' => PlanStanding::KINDS[$l['kind']], 'state_label' => PlanStanding::STATES[$l['state']], 'late' => in_array($l['state'], PlanStanding::LATE, true),
            'parts' => array_map(fn ($p) => array_intersect_key($p, $part), $l['parts'])] + array_intersect_key($l, $keep) + ['said' => null], $lines);
    }

    private function found(User $u, string $id): ?Plan
    {
        $p = Plan::query()->find($id);

        return $p !== null && PlanAccess::mayRead($u, (string) $p->company_id) ? $p : null;
    }

    private function missing(): Response
    {
        return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الخطة خارج ما يظهر لحسابك');
    }
}
