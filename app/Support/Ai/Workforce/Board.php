<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiHold;
use App\Models\AiRun;
use App\Models\Company;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;

/** **ما تعرضه الشاشةُ والجوالُ معاً** — بعين القارئ: ما لا يراه لا اسمَ له هنا ولا عدد */
final class Board
{
    /** @return array<string, mixed> */
    public static function card(User $u, AiDeployment $d): array
    {
        $runs = AiRun::query()->where('deployment_id', $d->id)->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN))->oldest('created_at')->oldest('id')->get();
        $now = $runs->firstWhere('state', 'running') ?? $runs->firstWhere('state', 'queued') ?? $runs->firstWhere('state', 'held');
        $hold = HoldBook::over($d);
        $draft = AiDeploymentVersion::query()->where('deployment_id', $d->id)->where('state', 'draft')->latest('number')->first();
        $why = $d->state === 'retired' ? null : ($d->version_id === null ? null : Judge::of($d->id, Acts::DRAFT));

        return ['id' => $d->id, 'name' => $d->name, 'role' => $d->role_key, 'role_label' => Roles::title($d->role_key), 'about' => Roles::get($d->role_key)['about'] ?? '',
            'company' => ['id' => $d->company_id, 'name' => (string) ($d->company?->name_ar ?: $d->company?->name_en)], 'responsible' => $d->responsible === null ? null : ['id' => (string) $d->responsible->id, 'name' => (string) $d->responsible->name],
            'state' => $d->state, 'state_label' => Staff::STATES[$d->state] ?? $d->state, 'level' => $d->version?->level, 'level_label' => $d->version === null ? null : Acts::LEVEL_WORDS[$d->version->level] ?? null,
            'hold' => $hold === null ? null : self::hold($u, $hold), 'stopped_why' => $why === null || $why->ok() || $hold !== null ? null : $why->why,
            'now' => $now === null ? null : self::brief($u, $now), 'queued' => $runs->whereIn('state', ['queued', 'running', 'held'])->count(),
            'waiting' => $runs->whereIn('state', ['review', 'blocked'])->count(), 'draft_terms' => $draft === null ? null : ['id' => $draft->id, 'number' => $draft->number, 'can_decide' => Staff::cannotDecide($u, $d, $draft) === null],
            'cost' => Door::seesCost($u, $d) ? Money::of($d) : null,
            'can' => ['give' => Orders::cannotGive($u, $d) === null, 'hold' => $d->state === 'active' && $hold?->scope !== 'deployment' && HoldBook::mayPlace($u, 'deployment', null, $d), 'manage' => $d->state !== 'retired' && Door::manages($u, $d->company_id)]];
    }

    /** @return array<string, mixed> */
    public static function hold(User $u, AiHold $h): array
    {
        return ['id' => $h->id, 'scope' => $h->scope, 'scope_label' => HoldBook::SCOPES[$h->scope], 'company_id' => $h->company_id, 'why' => $h->why, 'at' => $h->placed_at?->toIso8601String(),
            'by' => $h->placed_by === null ? null : User::withTrashed()->whereKey($h->placed_by)->value('name'), 'can_lift' => HoldBook::mayLift($u, $h)];
    }

    /** من حُجب عنه «المسؤول» في المهام لا يُقال له إن مهمّةً بيد موظفٍ رقمي. ومن يُسأل عن هذا الموظف يعرف عملَه */
    private static function hides(User $u, ?AiDeployment $d): bool
    {
        return hub_field_mode($u, 'tasks', 'assigneeId') === 'hide' && ($d === null || ! Door::runs($u, $d));
    }

    /** أهذه المهمّةُ بيد موظفٍ رقمي؟ null: محجوبٌ عن هذا القارئ */
    public static function digital(User $u, Task $t): ?bool
    {
        $id = $t->getAttribute('assignee_deployment_id');
        if (! self::hides($u, null)) return filled($id);

        return filled($id) && ! self::hides($u, AiDeployment::query()->find($id)) ? true : null;
    }

    /** سطرُ العمل: عنوانُ المهمّة لمن يراها ويرى مسؤولَها وحدَه @return array<string, mixed> */
    public static function brief(User $u, AiRun $r): array
    {
        return self::line($r, self::hides($u, $r->deployment) ? null : Drafts::task($u, $r->task_id));
    }

    /** @return array<string, mixed> */
    private static function line(AiRun $r, ?Task $t): array
    {
        return ['id' => $r->id, 'task_id' => $t === null ? null : (string) $t->id, 'task' => $t === null ? null : (string) $t->title, 'round' => $r->number, 'state' => $r->state, 'state_label' => AiRun::STATES[$r->state] ?? $r->state,
            'why' => $t === null ? null : $r->why, 'by_itself' => $r->came_from === 'self', 'at' => ($r->decided_at ?? $r->finished_at ?? $r->created_at)?->toIso8601String()];
    }

    /** الجولةُ كاملةً: المسودةُ ومصادرُها إن كان يرى مصادرَها، وإلا سببُ غيابها @return array<string, mixed> */
    public static function run(User $u, AiRun $r): array
    {
        return self::ofTask($u, $r->task_id, $r->id)[0] ?? self::one($u, $r, [], null);
    }

    /** @param array<string, array<string, mixed>> $follow @return array<string, mixed> */
    private static function one(User $u, AiRun $r, array $follow, ?AiRun $before): array
    {
        $open = $r->result !== null && Drafts::readable($u, $r);
        $no = $r->state === 'review' ? Drafts::cannotDecide($u, $r) : 'حُسمت أو لم تكتمل بعد';
        $d = $r->deployment;
        // سببُ الإعادة يُكتب عن مسودةٍ فيها أرقام: يقرؤه من تُفتح له تلك المسودةُ وحدَه
        $note = $r->note !== null && $before !== null && Drafts::readable($u, $before) ? $r->note : null;

        return self::line($r, Drafts::task($u, $r->task_id)) + ['deployment' => $d === null ? null : ['id' => $d->id, 'name' => $d->name, 'role_label' => Roles::title($d->role_key)], 'note' => $note,
            'figures_until' => $open ? $r->figures_until?->toDateString() : null, 'followup' => $open ? $follow[$r->id] ?? null : null,
            'draft' => $open ? $r->result : null, 'caveat' => $open ? $r->caveat : null, 'hidden' => $r->result !== null && ! $open, 'sources' => $open ? Drafts::sources($r) : [],
            'decided_by' => $r->decided_by === null ? null : User::withTrashed()->whereKey($r->decided_by)->value('name'), 'decision_note' => $open ? $r->decision_note : null,
            'cost' => $d !== null && Door::seesCost($u, $d) ? Money::ofRun($r->id) : null,
            'can_decide' => $no === null && Drafts::cannotFinish($u) === null, 'can_return' => $no === null && Orders::cannotReturn($r) === null, 'can_restart' => $r->state === 'blocked' && Orders::mayNotRestart($u, $r) === null];
    }

    /** جولاتُ مهمّةٍ يراها القارئ، الأحدثُ أوّلاً. ومن حُجب عنه مسؤولُها فله ما ينتظر قرارَه وحدَه @return list<array<string, mixed>> */
    public static function ofTask(User $u, string $taskId, ?string $only = null): array
    {
        if (Drafts::task($u, $taskId) === null) return [];
        $runs = AiRun::query()->with('deployment')->where('task_id', $taskId)->latest('number')->get();
        if ($runs->isEmpty()) return [];
        $follow = FollowUp::ofTask($u, $taskId);

        $out = [];
        foreach ($runs as $r) {
            if ($only !== null && $r->id !== $only) continue;
            $one = self::one($u, $r, $follow, $runs->firstWhere('number', $r->number - 1));
            if ($only !== null || $one['can_decide'] || $one['can_return'] || ! self::hides($u, $r->deployment)) $out[] = $one;
        }

        return $out;
    }

    /**
     * ما تعرضه صفحةُ المهمّة: جولاتُه عليها، ومن يأخذها. و`first`: ينتظر قراراً يملكه القارئ، فيسبق حقولَ المهمّة.
     *
     * @return array{runs:list<array<string, mixed>>, his:bool, who:array<string, string>, first:bool, take:bool}
     */
    public static function panel(?User $u, Task $t): array
    {
        if ($u === null || hub_is_client($u) || ! SchemaCache::hasTable('ai_deployments')) return ['runs' => [], 'his' => false, 'who' => [], 'first' => false, 'take' => false];
        $runs = self::ofTask($u, (string) $t->id);
        $digital = self::digital($u, $t);
        $his = $digital === true;

        return ['runs' => $runs, 'his' => $his, 'who' => $digital === false ? Orders::whoCanTake($u, $t) : [], 'first' => collect($runs)->contains(fn (array $r) => $r['can_decide'] || $r['can_return'] || $r['can_restart']),
            'take' => $his && Orders::cannotTake($u, $t) === null];
    }

    /** أسماءُ من بيده كلُّ مهمّةٍ في صفحةٍ واحدة، باستعلامٍ واحد، ولا استعلامَ إن لم تكن فيها واحدة @param iterable<object> $rows @return array<string, string> بمعرّف الموظف الرقمي */
    public static function names(iterable $rows): array
    {
        $ids = collect($rows)->map(fn ($r) => $r->assignee_deployment_id ?? null)->filter()->unique()->values();

        return $ids->isEmpty() ? [] : AiDeployment::query()->tap(fn ($q) => $q->whereIn('id', $ids))->pluck('name', 'id')->all();
    }

    /**
     * ما ينتظر هذا القارئَ: مسودةٌ يحسمها، وعملٌ توقّف يعيده، وشروطٌ يعتمدها. وما لا يملك قرارَه لا يُعدّ عليه.
     *
     * @param  iterable<AiDeployment>  $seen
     * @return list<array<string, mixed>>
     */
    public static function waiting(User $u, iterable $seen): array
    {
        $by = collect($seen)->keyBy('id');
        $out = [];
        foreach (AiDeploymentVersion::query()->tap(fn ($q) => $q->whereIn('deployment_id', $by->keys()))->where('state', 'draft')->oldest('created_at')->oldest('id')->get() as $v) {
            $d = $by[$v->deployment_id];
            if (Staff::cannotDecide($u, $d, $v) === null) $out[] = ['kind' => 'terms', 'label' => 'تنتظر اعتمادك', 'deployment_id' => $d->id, 'name' => $d->name, 'run_id' => null, 'task_id' => null, 'title' => 'شروط ' . $d->name . '، النسخة ' . $v->number, 'why' => null];
        }
        foreach (AiRun::query()->with('deployment')->tap(fn ($q) => $q->whereIn('deployment_id', $by->keys()))->tap(fn ($q) => $q->whereIn('state', ['review', 'blocked']))->oldest('created_at')->oldest('id')->tap(fn ($q) => $q->limit(100))->get() as $r) {
            $d = $by[$r->deployment_id];
            if ($r->state === 'review' ? Drafts::cannotDecide($u, $r) !== null : ! Door::runs($u, $d) || $d->state !== 'active') continue;
            $b = self::line($r, Drafts::task($u, $r->task_id));
            $out[] = ['kind' => $r->state, 'label' => AiRun::STATES[$r->state], 'deployment_id' => $d->id, 'name' => $d->name, 'run_id' => $r->id, 'task_id' => $b['task_id'], 'title' => $b['task'], 'why' => $b['why']];
        }

        return $out;
    }

    /** شركاتُ ما يراه ومعها ما يديره @param iterable<AiDeployment> $seen @return list<string> */
    public static function companyIds(User $u, iterable $seen): array
    {
        return array_values(array_unique([...collect($seen)->pluck('company_id')->all(), ...array_keys(Staff::companies($u))]));
    }

    /** إيقافٌ أوسعُ من موظفٍ واحد يملكه القارئ وليس قائماً @param list<string> $companyIds @return list<array{scope:string, company_id:?string, label:string}> */
    public static function widerStops(User $u, array $companyIds): array
    {
        $on = AiHold::query()->where('lifted_at', null)->where('scope', '!=', 'deployment')->get();
        $out = [];
        if (HoldBook::mayPlace($u, 'everything') && ! $on->contains('scope', 'everything')) $out[] = ['scope' => 'everything', 'company_id' => null, 'label' => HoldBook::SCOPES['everything']];
        foreach (Company::query()->tap(fn ($q) => $q->whereIn('id', $companyIds))->oldest('name_ar')->oldest('id')->get() as $c) {
            if (HoldBook::mayPlace($u, 'company', (string) $c->id) && ! $on->contains(fn (AiHold $h) => $h->scope === 'company' && $h->company_id === (string) $c->id)) {
                $out[] = ['scope' => 'company', 'company_id' => (string) $c->id, 'label' => 'كل الموظفين الرقميين في ' . ($c->name_ar ?: $c->name_en)];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function overview(User $u): array
    {
        $seen = Staff::visible($u);
        $companies = self::companyIds($u, $seen);

        return ['employees' => $seen->map(fn (AiDeployment $d) => self::card($u, $d))->values()->all(), 'waiting' => self::waiting($u, $seen),
            'holds' => HoldBook::standing($companies)->where('scope', '!=', 'deployment')->map(fn (AiHold $h) => self::hold($u, $h) + ['company' => $h->company_id === null ? null : Company::query()->whereKey($h->company_id)->value('name_ar')])->values()->all(),
            'can_stop' => self::widerStops($u, $companies), 'off' => array_values(array_diff($seen->pluck('company_id')->unique()->all(), CompanyFeatures::onlyEnabled(Judge::FEATURE, $companies)))];
    }

    /** ما ينتظر الاعتمادَ من شروطه، وهل يعتمده هذا القارئ، ولماذا لا @return array<string, mixed>|null */
    public static function draft(User $u, AiDeployment $d): ?array
    {
        $v = Staff::waitingTerms($d);
        $no = $v === null ? null : Staff::cannotDecide($u, $d, $v);

        return $v === null ? null : self::terms($v) + ['can_decide' => $no === null, 'why_not' => $no];
    }

    /** @return array<string, mixed> شروطُ نسخةٍ كما تُقرأ */
    public static function terms(AiDeploymentVersion $v): array
    {
        return ['id' => $v->id, 'number' => $v->number, 'state' => $v->state, 'responsible' => ['id' => $v->responsible_user_id, 'name' => (string) $v->responsible?->name], 'skills' => array_map(fn (string $s) => ['key' => $s, 'label' => Roles::skill($s)], array_values((array) $v->skills)),
            'level' => $v->level, 'level_label' => Acts::LEVEL_WORDS[$v->level] ?? '', 'cadence' => $v->cadence, 'cadence_label' => Staff::CADENCES[(string) $v->cadence] ?? null, 'run_cap' => Money::usd($v->run_cap_micro), 'month_cap' => Money::usd($v->month_cap_micro),
            'instructions' => $v->instructions, 'seal' => $v->state === 'draft' ? $v->seal() : null, 'written_by' => User::withTrashed()->whereKey($v->created_by)->value('name'), 'decided_by' => $v->decided_by === null ? null : User::withTrashed()->whereKey($v->decided_by)->value('name'), 'decided_at' => $v->decided_at?->toIso8601String(), 'note' => $v->decision_note];
    }
}
