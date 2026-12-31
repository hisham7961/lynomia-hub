<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiHold;
use App\Models\AiOffice;
use App\Models\AiRun;
use App\Models\Company;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Once;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Collection;

/** **ما تعرضه الشاشةُ والجوالُ معاً** — بعين القارئ: ما لا يراه لا اسمَ له هنا ولا عدد */
final class Board
{
    /** @return array<string, mixed> */
    public static function card(User $u, AiDeployment $d): array
    {
        return self::cards($u, [$d])[0];
    }

    /**
     * بطاقاتُ دفعةٍ معاً: عملُها وإيقافُها وشروطُها المنتظرةُ وكلفتُها والحكمُ عليها، يُقرأ كلٌّ منها مرّةً للدفعة لا لكلِّ بطاقة.
     *
     * @param  iterable<AiDeployment>  $all
     * @return list<array<string, mixed>>
     */
    public static function cards(User $u, iterable $all, Once $once = new Once): array
    {
        $all = collect($all)->values();
        $ids = $all->pluck('id');
        $open = AiRun::query()->tap(fn ($q) => $q->whereIn('deployment_id', $ids)->whereIn('state', AiRun::OPEN))->oldest('created_at')->oldest('id')->get()->groupBy('deployment_id');
        $now = $open->map(fn (Collection $runs) => $runs->firstWhere('state', 'running') ?? $runs->firstWhere('state', 'queued') ?? $runs->firstWhere('state', 'held'))->filter();
        $tasks = Drafts::tasks($u, $now->pluck('task_id'));
        $over = HoldBook::overMany($all);
        $holds = self::holds($u, $over, $all);
        $drafts = AiDeploymentVersion::query()->tap(fn ($q) => $q->whereIn('deployment_id', $ids))->where('state', 'draft')->oldest('number')->get()->keyBy('deployment_id');
        $judged = Judge::many($ids->all(), Acts::DRAFT);
        $cost = Money::ofMany($all->filter(fn (AiDeployment $d) => Door::seesCost($u, $d)));

        return $all->map(function (AiDeployment $d) use ($u, $open, $now, $tasks, $over, $holds, $drafts, $judged, $cost, $once): array {
            $runs = $open->get($d->id) ?? new Collection;
            $hold = $over[$d->id] ?? null;
            $draft = $drafts->get($d->id);
            $r = $now->get($d->id);
            $why = $d->state === 'retired' || $d->version_id === null || $hold !== null || $judged[$d->id]->ok() ? null : $judged[$d->id]->why;

            return ['id' => $d->id, 'name' => $d->name, 'role' => $d->role_key, 'role_label' => Roles::title($d->role_key), 'about' => Roles::get($d->role_key)['about'] ?? '',
                'company' => ['id' => $d->company_id, 'name' => (string) ($d->company?->name_ar ?: $d->company?->name_en)], 'office' => filled($d->office_id ?? null) && $d->office !== null ? ['id' => $d->office->id, 'name' => $d->office->name] : null, 'responsible' => $d->responsible === null ? null : ['id' => (string) $d->responsible->id, 'name' => (string) $d->responsible->name],
                'state' => $d->state, 'state_label' => Staff::STATES[$d->state] ?? $d->state, 'level' => $d->version?->level, 'level_label' => $d->version === null ? null : Acts::LEVEL_WORDS[$d->version->level] ?? null,
                'hold' => $hold === null ? null : $holds[$hold->id], 'stopped_why' => $why,
                'now' => $r === null ? null : self::line($u, $r, self::hides($u, $d) ? null : $tasks[$r->task_id] ?? null), 'queued' => $runs->whereIn('state', ['queued', 'running', 'held'])->count(),
                'waiting' => $runs->whereIn('state', ['review', 'blocked'])->count(), 'draft_terms' => $draft === null ? null : ['id' => $draft->id, 'number' => $draft->number, 'can_decide' => Staff::cannotDecide($u, $d, $draft, $once) === null],
                'cost' => $cost[$d->id] ?? null,
                'can' => ['give' => Orders::mayNotGive($u, $d) === null && $judged[$d->id]->ok(), 'hold' => $d->state === 'active' && $hold?->scope !== 'deployment' && HoldBook::mayPlace($u, 'deployment', null, $d), 'manage' => $d->state !== 'retired' && Door::manages($u, $d->company_id)]];
        })->all();
    }

    /** @return array<string, mixed> */
    public static function hold(User $u, AiHold $h): array
    {
        return self::holds($u, [$h])[$h->id];
    }

    /** @param iterable<AiHold> $all @param iterable<AiDeployment> $known ما في اليد ممّا أُوقف @return array<string, array<string, mixed>> بمعرّف الإيقاف */
    private static function holds(User $u, iterable $all, iterable $known = []): array
    {
        $all = collect($all)->keyBy('id');
        if ($all->isEmpty()) return [];
        $names = Company::query()->tap(fn ($q) => $q->whereIn('id', $all->pluck('company_id')->filter()->unique()->values()))->pluck('name_ar', 'id');
        $people = User::withTrashed()->tap(fn ($q) => $q->whereIn('id', $all->pluck('placed_by')->filter()->unique()->values()))->pluck('name', 'id');
        $of = collect($known)->keyBy('id');
        $offices = $all->pluck('office_id')->filter()->unique()->values();
        $called = $offices->isEmpty() ? collect() : AiOffice::query()->tap(fn ($q) => $q->whereIn('id', $offices))->pluck('name', 'id');

        return $all->map(fn (AiHold $h) => ['id' => $h->id, 'scope' => $h->scope, 'scope_label' => HoldBook::SCOPES[$h->scope], 'company_id' => $h->company_id, 'company' => $names[(string) $h->company_id] ?? null, 'office' => $called[(string) $h->office_id] ?? null, 'why' => $h->why, 'at' => $h->placed_at?->toIso8601String(),
            'by' => $people[(string) $h->placed_by] ?? null, 'can_lift' => HoldBook::mayLift($u, $h, $of->get((string) $h->deployment_id))])->all();
    }

    /** من حُجب عنه «المسؤول» في المهام لا يُقال له إن مهمّةً بيد موظفٍ رقمي. ومن يُسأل عن هذا الموظف يعرف عملَه */
    public static function hides(User $u, ?AiDeployment $d): bool
    {
        return hub_field_mode($u, 'tasks', 'assigneeId') === 'hide' && ($d === null || ! Door::runs($u, $d));
    }

    /** عنوانُ المهمّة، وnull لمن حُجب عنه الحقل */
    public static function title(User $u, Task $t): ?string
    {
        return hub_field_mode($u, 'tasks', 'title') === 'hide' ? null : (string) $t->title;
    }

    /** جولةٌ في قائمة: ما كان لمن لا يرى مهمّتَها بلا عنوانٍ ولا سبب @return array<string, mixed> */
    public static function row(User $u, AiRun $r, AiDeployment $d, ?Task $t): array
    {
        $b = self::line($u, $r, self::hides($u, $d) ? null : $t);

        return ['run_id' => $r->id, 'deployment_id' => $d->id, 'name' => $d->name, 'task_id' => $b['task_id'], 'title' => $b['task'], 'state' => $b['state'], 'state_label' => $b['state_label'], 'why' => $b['why'], 'at' => $b['at']];
    }

    /** أهذه المهمّةُ بيد موظفٍ رقمي؟ null: محجوبٌ عن هذا القارئ */
    public static function digital(User $u, Task $t): ?bool
    {
        $id = $t->getAttribute('assignee_deployment_id');
        if (! self::hides($u, null)) return filled($id);

        return filled($id) && ! self::hides($u, AiDeployment::query()->find($id)) ? true : null;
    }

    /** آخرُ أعماله سطراً سطراً: عنوانُ المهمّة لمن يراها ويرى مسؤولَها وحدَه @return list<array<string, mixed>> */
    public static function recent(User $u, AiDeployment $d): array
    {
        $runs = AiRun::query()->where('deployment_id', $d->id)->latest('created_at')->latest('id')->tap(fn ($q) => $q->limit(20))->get();
        $tasks = self::hides($u, $d) ? [] : Drafts::tasks($u, $runs->pluck('task_id'));

        return array_values($runs->map(fn (AiRun $r) => self::line($u, $r, $tasks[$r->task_id] ?? null))->all());
    }

    /** @return array<string, mixed> */
    private static function line(User $u, AiRun $r, ?Task $t): array
    {
        return ['id' => $r->id, 'task_id' => $t === null ? null : (string) $t->id, 'task' => $t === null ? null : self::title($u, $t), 'round' => $r->number, 'state' => $r->state, 'state_label' => AiRun::STATES[$r->state] ?? $r->state,
            'why' => $t === null ? null : $r->why, 'by_itself' => $r->came_from !== 'person', 'at' => ($r->decided_at ?? $r->finished_at ?? $r->created_at)?->toIso8601String()];
    }

    /** الجولةُ كاملةً: المسودةُ ومصادرُها إن كان يرى مصادرَها، وإلا سببُ غيابها @return array<string, mixed> */
    public static function run(User $u, AiRun $r): array
    {
        return self::ofTask($u, $r->task_id, $r->id)[0] ?? self::one($u, $r, [], null);
    }

    /**
     * آخرُ جولةٍ في كلِّ مهمّةٍ يراها القارئ، كما في `ofTask`، بقراءةٍ واحدةٍ لها كلِّها.
     *
     * @param  list<string>  $taskIds
     * @return array<string, array{run:AiRun, row:array<string, mixed>}> بمعرّف المهمّة
     */
    public static function latest(User $u, array $taskIds): array
    {
        $tasks = Drafts::tasks($u, $taskIds);
        if ($tasks === []) return [];
        $by = AiRun::query()->with(['deployment.version', 'deployment.office.responsible', 'deployment.company'])->tap(fn ($q) => $q->whereIn('task_id', array_keys($tasks)))->latest('number')->latest('id')->get()->groupBy('task_id');
        $last = $by->map(fn (Collection $runs) => $runs[0]);
        $before = $by->map(fn (Collection $runs) => $runs->firstWhere('number', $runs[0]->number - 1));
        $read = Drafts::readableAmong($u, [...$last->values()->all(), ...$before->filter()->values()->all()]);
        $said = Reviews::ofMany($last->pluck('id')->all());
        $wait = $last->filter(fn (AiRun $r) => $r->state === 'review' && isset($read[$r->id]) && ! $said->has($r->id));
        $names = User::withTrashed()->tap(fn ($q) => $q->whereIn('id', $last->pluck('decided_by')->merge($said->pluck('reviewer_id'))->filter()->unique()->values()))->pluck('name', 'id');
        $known = ['tasks' => $tasks, 'read' => $read, 'said' => $said, 'makers' => $wait->isEmpty() || ! Reviews::ready() ? [] : Reviews::makers($wait), 'cost' => Money::ofRuns(array_values($last->pluck('id')->all())),
            'once' => new Once($names->mapWithKeys(fn ($n, $id) => ['name:' . $id => $n])->all())];
        $follow = FollowUp::ofTasks($u, array_keys($tasks));
        $out = [];
        foreach ($last as $task => $r) {
            $one = self::one($u, $r, $follow, $before[$task], $known);
            if ($one['can_decide'] || $one['can_return'] || ! self::hides($u, $r->deployment)) $out[(string) $task] = ['run' => $r, 'row' => $one];
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $follow @param array{tasks?:array<string, Task>, read?:array<string, true>, said?:\Illuminate\Support\Collection<string, \App\Models\AiReview>, makers?:array<string, list<string>>, cost?:array<string, array<string, mixed>>, once?:Once} $known ما قُرئ للدفعة @return array<string, mixed> */
    private static function one(User $u, AiRun $r, array $follow, ?AiRun $before, array $known = []): array
    {
        $once = $known['once'] ?? new Once;
        $reads = fn (AiRun $x): bool => $x->result !== null && (isset($known['read']) ? isset($known['read'][$x->id]) : Drafts::readable($u, $x));
        $open = $reads($r);
        $no = $r->state === 'review' ? Drafts::cannotDecide($u, $r, $open) : 'حُسمت أو لم تكتمل بعد';
        $d = $r->deployment;
        // سببُ الإعادة يُكتب عن مسودةٍ فيها أرقام: يقرؤه من تُفتح له تلك المسودةُ وحدَه
        $note = $r->note !== null && $before !== null && $reads($before) ? $r->note : null;

        $review = $open && Reviews::ready() ? Reviews::show($u, $r, isset($known['said']) ? $known['said']->get($r->id) : false, $known['makers'][$r->id] ?? null, $once) : null;

        return self::line($u, $r, isset($known['tasks']) ? $known['tasks'][$r->task_id] ?? null : Drafts::task($u, $r->task_id)) + ['review' => $review, 'fault' => $open && $r->fault !== null ? Reviews::FAULTS[$r->fault] ?? $r->fault : null, 'deployment' => $d === null ? null : ['id' => $d->id, 'name' => $d->name, 'role_label' => Roles::title($d->role_key)], 'note' => $note,
            'figures_until' => $open ? $r->figures_until?->toDateString() : null, 'followup' => $open ? $follow[$r->id] ?? null : null,
            'draft' => $open ? $r->result : null, 'caveat' => $open ? $r->caveat : null, 'hidden' => $r->result !== null && ! $open, 'sources' => $open ? Drafts::sources($r) : [],
            'decided_by' => $r->decided_by === null ? null : $once->of('name:' . $r->decided_by, fn () => User::withTrashed()->whereKey($r->decided_by)->value('name')), 'decision_note' => $open ? $r->decision_note : null,
            'cost' => $d !== null && $once->of('cost:' . $d->id, fn () => Door::seesCost($u, $d)) ? $known['cost'][$r->id] ?? Money::ofRun($r->id) : null,
            'can_decide' => $no === null && ($review['waits'] ?? null) === null && Drafts::cannotFinish($u) === null, 'can_return' => $no === null && Orders::cannotReturn($r) === null, 'can_restart' => ($r->state === 'blocked' || Orders::waitsForItsTime($r)) && Orders::mayNotRestart($u, $r) === null];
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
    public static function waiting(User $u, iterable $seen, Once $once = new Once): array
    {
        $by = collect($seen)->keyBy('id');
        $out = [];
        foreach (AiDeploymentVersion::query()->tap(fn ($q) => $q->whereIn('deployment_id', $by->keys()))->where('state', 'draft')->oldest('created_at')->oldest('id')->get() as $v) {
            $d = $by[$v->deployment_id];
            if (Staff::cannotDecide($u, $d, $v, $once) === null) $out[] = ['kind' => 'terms', 'label' => 'تنتظر اعتمادك', 'deployment_id' => $d->id, 'name' => $d->name, 'run_id' => null, 'task_id' => null, 'title' => 'شروط ' . $d->name . '، النسخة ' . $v->number, 'why' => null];
        }
        $runs = AiRun::query()->tap(fn ($q) => $q->whereIn('deployment_id', $by->keys())->whereIn('state', ['review', 'blocked']))->oldest('created_at')->oldest('id')->get();
        $read = Drafts::readableAmong($u, $runs->where('state', 'review'));
        $tasks = Drafts::tasks($u, $runs->pluck('task_id'));
        foreach ($runs as $r) $r->setRelation('deployment', $by[$r->deployment_id]);
        $drafts = $runs->filter(fn (AiRun $r) => $r->state === 'review' && isset($read[$r->id]));
        if (Reviews::ready() && $drafts->isNotEmpty()) (new \Illuminate\Database\Eloquent\Collection($by->all()))->loadMissing('office');
        $drafts = $drafts->filter(Reviews::needed(...));
        $said = Reviews::ofMany($drafts->pluck('id')->all());
        $makers = $drafts->isEmpty() ? [] : Reviews::makers($drafts);
        foreach ($runs as $r) {
            $d = $by[$r->deployment_id];
            if (isset($makers[$r->id]) && ! $said->has($r->id) && Reviews::mayNotReview($u, $r, true, $makers[$r->id], $once) === null) {
                $b = self::line($u, $r, $tasks[$r->task_id] ?? null);
                $out[] = ['kind' => 'check', 'label' => 'تنتظر مراجعة مستقلة منك', 'deployment_id' => $d->id, 'name' => $d->name, 'run_id' => $r->id, 'task_id' => $b['task_id'], 'title' => $b['task'], 'why' => null];
                continue;
            }
            if ($r->state === 'review' ? Drafts::cannotDecide($u, $r, isset($read[$r->id])) !== null : ! Door::runs($u, $d) || $d->state !== 'active') continue;
            $b = self::line($u, $r, $tasks[$r->task_id] ?? null);
            $out[] = ['kind' => $r->state, 'label' => AiRun::STATES[$r->state], 'deployment_id' => $d->id, 'name' => $d->name, 'run_id' => $r->id, 'task_id' => $b['task_id'], 'title' => $b['task'], 'why' => $r->state === 'review' ? (($v = $said->get($r->id)) === null || $v->verdict !== 'ok' ? Reviews::waits($u, $r, $v) : $once->of('waits:' . $v->reviewer_id, fn () => Reviews::waits($u, $r, $v))) : $b['why']];
        }

        return $out;
    }

    /** شركاتُ ما يراه ومعها ما يديره @param iterable<AiDeployment> $seen @return list<string> */
    public static function companyIds(User $u, iterable $seen): array
    {
        return array_values(array_unique([...collect($seen)->pluck('company_id')->all(), ...Offices::visible($u)->pluck('company_id')->all(), ...array_keys(Staff::companies($u))]));
    }

    /** إيقافٌ أوسعُ من موظفٍ واحد يملكه القارئ وليس قائماً @param list<string> $companyIds @return list<array{scope:string, company_id:?string, label:string}> */
    public static function widerStops(User $u, array $companyIds): array
    {
        $on = AiHold::query()->where('lifted_at', null)->tap(fn ($q) => $q->whereIn('scope', ['company', 'everything']))->get();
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
        $once = new Once;

        // إيقافُ مكتبٍ لا يراه القارئُ ولا يرى أحداً فيه لا يُقال له
        $offices = $seen->pluck('office_id')->merge(array_column($desks = Offices::cards($u, $seen), 'id'))->filter()->unique();
        $holds = HoldBook::standing($companies)->filter(fn (AiHold $h) => $h->scope !== 'deployment' && ($h->scope !== 'office' || $offices->contains($h->office_id)));

        return ['employees' => self::cards($u, $seen, $once), 'offices' => $desks, 'waiting' => self::waiting($u, $seen, $once), 'holds' => array_values(self::holds($u, $holds)),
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
