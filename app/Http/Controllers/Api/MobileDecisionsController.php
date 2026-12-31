<?php

namespace App\Http\Controllers\Api;

use App\Models\Decision;
use App\Models\DecisionRound;
use App\Models\User;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\CeoBoard;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Api;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ما يقرؤه صاحبُ القرار على الهاتف: شركاتُه جنباً إلى جنب، وقراراتُه بخياراتها ودليلها وما حدث. بقارئ الويب وبابِه، والكتابةُ والاعتمادُ من الويب.
 *
 * الأصل: premier-dash bcbd06372 mobile/lib/ui/screens/{dashboard_screen,decisions_screen}.dart
 */
class MobileDecisionsController extends MobileWorkflowController
{
    /** @return array{companies: bool, decisions: bool} */
    public static function access(?User $u): array
    {
        return ['companies' => $u !== null && hub_is_owner($u), 'decisions' => $u !== null && hub_can($u, 'decisions', 'v')];
    }

    private function deny(Request $r, string $of): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return self::access($r->user())[$of] ? null : Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
    }

    /** `GET ops/companies` */
    public function companies(Request $r): Response
    {
        if ($deny = $this->deny($r, 'companies')) return $deny;
        /** @var User $u */
        $u = $r->user();
        $s = CeoBoard::sales($u);
        $w = CeoBoard::weeks($u);

        return $this->ok(['period' => $s['period'], 'before' => $s['before'], 'more' => $s['more'],
            'items' => array_map(fn (array $c) => ['id' => $c['id'], 'name' => $c['name'], 'figures' => array_map(fn (array $a) => ['currency_label' => $a['currency'] === null ? null : CurrencyCode::label($a['currency'])]
                + array_intersect_key($a, array_flip(['metric', 'label', 'state', 'reason', 'currency', 'decimals', 'period', 'comparison', 'current', 'previous', 'delta', 'pct', 'direction'])), $c['cards'])], $s['rows']),
            'weeks' => $w['weeks'] ?? [], 'silent' => $w['silent'] ?? [],
            'sets' => array_map(fn (array $x) => ['currency' => $x['currency'], 'currency_label' => CurrencyCode::label($x['currency']),
                'items' => array_map(fn (array $i) => ['id' => (string) $i['key'], 'name' => $i['name'], 'values' => array_column($i['bars'], 'value')], $x['items'])], $w['sets'] ?? [])]);
    }

    /** `GET ops/decisions` — النافذُ الذي لم تُسجَّل نتيجتُه، الأقربُ مراجعةً أوّلاً */
    public function decisions(Request $r): Response
    {
        if ($deny = $this->deny($r, 'decisions')) return $deny;
        /** @var User $u */
        $u = $r->user();
        $all = DecisionCase::dueBy($u);
        // `decision_rounds` قد لا تكون موجودةً قبل الهجرة: و`dueBy` عندها null
        $rows = $all === null ? null : $all->select(FieldMask::hidden('decisions', 'title') ? ['id'] : ['id', 'title'])->addSelect(['review_on' => DecisionRound::query()->select('review_on')->whereColumn('decision_id', 'decisions.id')->where('state', 'agreed')->orderByDesc('round')->limit(1)])
            ->orderBy('review_on')->orderBy('id')->paginate(50, ['*'], 'page', max(1, $r->integer('page', 1)));
        $today = today()->toDateString();

        return $this->ok(['due' => DecisionCase::toReview($u), 'count' => $rows?->total() ?? 0, 'page' => $rows?->currentPage() ?? 1, 'pages' => $rows?->lastPage() ?? 1,
            'items' => $rows === null ? [] : array_map(fn (object $d) => ['id' => (string) $d->id, 'title' => FieldMask::title('decisions', $d), 'review_on' => $on = substr((string) $d->review_on, 0, 10), 'due' => $on <= $today], $rows->items())]);
    }

    /** `GET ops/decisions/{id}` */
    public function decision(Request $r, string $id): Response
    {
        if ($deny = $this->deny($r, 'decisions')) return $deny;
        /** @var User $u */
        $u = $r->user();
        $d = hub_scope(Decision::query(), 'decisions', $u)->find($id);
        $p = $d === null ? null : DecisionCase::page($u, $d);
        if ($p === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود أو خارج ما يظهر لحسابك');
        /** @var ?DecisionRound $rd */
        $rd = $p['round'];
        $said = fn (?string $v) => $p['words'] ? $v : null;
        $day = fn ($v) => $v?->toDateString();
        $names = $p['options']->pluck('name', 'id');
        $w = $p['weighing'];
        $tasks = FieldMask::hidden('tasks', 'decisionId') ? null : $p['tasks'];
        $mum = FieldMask::hidden('tasks', 'status');

        return $this->ok(['id' => (string) $d->id, 'title' => FieldMask::title('decisions', $d), 'words_hidden' => ! $p['words'],
            'state' => $rd->state ?? 'draft', 'state_label' => DecisionCase::STATES[$rd->state ?? 'draft'], 'round' => $rd->round ?? 1, 'lacks' => $p['lacks'],
            'currency' => CurrencyCode::iso($rd?->currency) ?? $rd?->currency, 'currency_label' => ($iso = CurrencyCode::iso($rd?->currency)) === null ? $rd?->currency : CurrencyCode::label($iso), 'cash_available' => $rd?->cash_available, 'says' => $w['says'] ?? null, 'because' => $w['because'] ?? [], 'sure' => $w['sure'] ?? null, 'ahead' => $w['best'] ?? null,
            'chosen' => $rd?->chosen_option_id, 'chosen_why' => $said($rd?->chosen_why),
            'options' => $p['options']->map(function ($o) use ($w, $p, $said) {
                $x = $w['rows'][$o->id];
                $s = $p['evidence']['strength'][$o->id] ?? null;

                return ['id' => (string) $o->id, 'name' => $o->name, 'nothing' => $o->is_nothing, 'gain' => $o->gain, 'worst' => $o->worst, 'cash_need' => $o->cash_need, 'risk' => $said($o->risk),
                    'score' => $x['score'], 'low' => $x['low'], 'high' => $x['high'], 'known_pct' => $x['coverage'], 'blockers' => array_values($x['blockers']),
                    'evidence' => $o->is_nothing ? null : ($s['level'] ?? Evidence::UNKNOWN), 'evidence_label' => $o->is_nothing ? null : Evidence::LEVELS[$s['level'] ?? Evidence::UNKNOWN],
                    'marks' => array_map(fn (string $k) => ['key' => $k, 'label' => Criteria::LABELS[$k], 'weight' => (string) ($p['by']['weights'][$k] ?? '0'), 'value' => $x['marks'][$k]['value'], 'why' => $x['marks'][$k]['why'], 'blocks' => (bool) $x['marks'][$k]['blocks']], array_keys(Criteria::LABELS))];
            })->values()->all(),
            'expected' => $rd?->expected_value === null ? null : ['measure' => $said($rd->measure), 'unit' => $rd->measure_unit, 'higher_is_better' => $rd->higher_is_better, 'tolerance_pct' => $rd->tolerance,
                'before' => $rd->before_value, 'expected' => $rd->expected_value, 'actual' => $rd->actual_value, 'review_on' => $day($rd->review_on), 'due' => $rd->state === 'agreed' && $rd->review_on?->lte(today()) === true,
                'outcome' => $rd->outcome, 'outcome_label' => $rd->outcome === null ? null : DecisionCase::OUTCOMES[$rd->outcome], 'off_pct' => $p['judged']['off_percent'] ?? null, 'note' => $said($rd->outcome_note)],
            'evidence' => $p['evidence']['rows']->map(fn (array $e) => ['role' => $e['role'], 'role_label' => Evidence::ROLES[$e['role']], 'kind' => $e['kind'], 'kind_label' => Evidence::kindLabel($e['kind']), 'about' => $names[$e['option']] ?? null,
                'label' => $e['label'], 'figure' => $e['figure'] === null ? null : ['label' => $e['figure']['label'], 'value' => $e['figure']['value'] === '•••' ? null : $e['figure']['value']], 'statement' => $said($e['statement']), 'url' => $e['url'], 'target' => Inbox::target($e['link']), 'seen_on' => $day($e['seen_on']), 'stale' => $e['stale']])->all(),
            'evidence_withheld' => $p['evidence']['withheld'],
            'tasks' => $tasks === null ? null : $tasks->map(fn ($t) => ['id' => (string) $t->id, 'title' => FieldMask::title('tasks', $t), 'status' => $mum ? null : $t->status])->values()->all(),
            'before' => $p['before']->map(fn (DecisionRound $b) => ['round' => $b->round, 'state_label' => DecisionCase::STATES[$b->state], 'chosen' => $b->options->firstWhere('id', $b->chosen_option_id)?->name, 'agreed_on' => $day($b->agreed_at),
                'unit' => $b->measure_unit, 'expected' => $b->expected_value, 'actual' => $b->actual_value])->values()->all(),
        ]);
    }
}
