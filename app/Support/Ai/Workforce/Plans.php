<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiPlan;
use App\Models\AiPlanStep;
use App\Models\AiRun;
use App\Models\Company;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Auditor\AuditorAi;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * (C-060) **طلبٌ واحدٌ يصير خطةً من كتيّب، وكلُّ خطوةٍ مهمّةٌ في `tasks` بيد موظفٍ رقميّ.** القواعدُ تقرأ الطلب أوّلاً. وما لم تعرفه يختار له
 * إنسان، أو يُسأل نموذجٌ أيُّ كتيّبٍ يناسبه، ولا يُقبل منه إلا مفتاحُ كتيّبٍ قائم. ولا تبدأ خطوةٌ قبل أن يُسندها إنسانٌ رآها.
 *
 * لا طابورَ هنا ولا كلفة: الجولاتُ في `ai_runs` والسقوفُ في الشروط والميزانيّات كأيّ مهمّة.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Plans/{ByAModel,PlanCheck,CarriesOut,Team}.php (أُعيدت كتابتُه)
 */
final class Plans
{
    public const AUDIT_GIVE = 'إسناد خطة إلى موظفين رقميين';

    public const AUDIT_MODEL = 'قراءة طلب بنموذج لاختيار كتيّبه';

    public const STATES = ['proposed' => 'تنتظر أن تُسندها', 'given' => 'أُسندت', 'dropped' => 'تُركت'];

    public const CHOSEN = ['rules' => 'من كلمات الطلب', 'model' => 'اقترحه نموذج', 'person' => 'اختاره إنسان'];

    public const MAX_REQUEST = 2000;

    private const MODEL_OUTPUT = 60;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_plan_steps') && SchemaCache::hasTable('ai_plans');
    }

    /** شركاتٌ له فيها موظفٌ رقميٌّ يُسند إليه عملاً جديداً @return array<string, string> */
    public static function companies(User $u): array
    {
        if (! self::ready() || ! TwoPeople::isPerson($u) || hub_is_client($u)) return [];
        $ids = self::crew($u)->pluck('company_id')->unique()->values();
        $on = $ids->isEmpty() ? [] : CompanyFeatures::onlyEnabled(Judge::FEATURE, $ids->all());

        return $on === [] ? [] : Company::query()->tap(fn ($q) => $q->whereIn('id', $on))->oldest('name_ar')->oldest('id')->get()->mapWithKeys(fn (Company $c) => [(string) $c->id => (string) ($c->name_ar ?: $c->name_en)])->all();
    }

    /** من يُسند إليهم هذا القارئ @return \Illuminate\Support\Collection<int, AiDeployment> */
    private static function crew(User $u, ?string $companyId = null): \Illuminate\Support\Collection
    {
        return AiDeployment::query()->with(['version', 'company', 'office'])->where('state', 'active')->tap(fn ($q) => $companyId === null ? $q : $q->where('company_id', $companyId))->oldest('created_at')->oldest('id')->get()
            ->filter(fn (AiDeployment $d) => Orders::mayNotGive($u, $d) === null)->values()->toBase();
    }

    /**
     * ما كتبه هو، وما كُتب في شركةٍ يديرها.
     *
     * @return \Illuminate\Database\Eloquent\Builder<AiPlan>
     */
    private static function readable(User $u): \Illuminate\Database\Eloquent\Builder
    {
        $mine = hub_company_ids($u);

        $q = AiPlan::query();
        if ($mine !== null) $q->whereIn('company_id', $mine);
        // نصُّ الطلب هو وصفُ مهامّه: من لا يرى المهامَّ لا يفتح طلبَ غيره
        if (! \App\Support\Ai\Center\AiAccess::canManage($u) || ! hub_can($u, 'tasks', 'v')) $q->where('asked_by', $u->id);

        return $q;
    }

    /** أيقرأ نصَّ الطلب؟ كاتبُه، ومن يرى عنوانَ المهام ووصفَها ومهمّةً من مهامّه */
    private static function reads(User $u, AiPlan $p): bool
    {
        if ((string) $p->asked_by === (string) $u->id) return true;
        foreach (['title', 'desc', 'description'] as $f) if (hub_field_mode($u, 'tasks', $f) === 'hide') return false;
        $tasks = $p->steps->pluck('task_id')->filter();

        return $tasks->isEmpty() || Drafts::tasks($u, $tasks) !== [];
    }

    public static function find(User $u, string $id): ?AiPlan
    {
        return self::ready() && ! hub_is_client($u) ? self::readable($u)->with(['steps', 'company'])->find($id) : null;
    }

    /** آخرُ ما لم يُترك @return list<array{id:string, request:?string, title:?string, state:string, state_label:string, at:?string}> */
    public static function recent(User $u): array
    {
        if (! self::ready() || hub_is_client($u)) return [];

        return array_values(self::readable($u)->with('steps')->where('state', '!=', 'dropped')->tap(fn ($q) => $q->latest('created_at')->latest('id')->limit(10))->get()
            ->map(fn (AiPlan $p) => ['id' => $p->id, 'request' => self::reads($u, $p) ? \Illuminate\Support\Str::limit($p->request, 120, '…') : null, 'title' => Playbooks::all()[(string) $p->playbook]['title'] ?? null, 'state' => $p->state, 'state_label' => self::STATES[$p->state], 'at' => $p->created_at?->toIso8601String()])->all());
    }

    /** @return array{ok:bool, why?:string, plan?:AiPlan} */
    public static function propose(User $u, string $companyId, string $request): array
    {
        if (! isset(self::companies($u)[$companyId])) return ['ok' => false, 'why' => 'لا موظف رقمي تُسند إليه عملاً في هذه الشركة'];
        $request = mb_substr(trim(Redactor::text($request)), 0, self::MAX_REQUEST);
        if (mb_strlen($request) < 4) return ['ok' => false, 'why' => 'اكتب المطلوب'];
        $key = Playbooks::read($request)['playbook'];

        return ['ok' => true, 'plan' => AiPlan::create(['company_id' => $companyId, 'asked_by' => $u->id, 'request' => $request, 'state' => 'proposed'] + self::book($key, 'rules'))];
    }

    /** @return array<string, mixed> */
    private static function book(?string $key, string $by): array
    {
        return $key === null ? [] : ['playbook' => $key, 'playbook_version' => Playbooks::all()[$key]['version'], 'chosen_by' => $by];
    }

    /** ما بقي ينتظر، لمن كتبه وحدَه: الخطةُ تُسند باسمه */
    public static function mayNotChange(User $u, AiPlan $p): ?string
    {
        return (string) $p->asked_by === (string) $u->id && TwoPeople::isPerson($u) ? null : 'يُكمل الخطة من كتب طلبها';
    }

    private static function closed(AiPlan $p): ?string
    {
        return $p->state === 'proposed' ? null : 'حُسمت هذه الخطة من قبل';
    }

    /** @return array{ok:bool, why?:string} */
    public static function choose(User $u, AiPlan $p, string $key, string $by = 'person'): array
    {
        if (($no = self::mayNotChange($u, $p) ?? self::closed($p)) !== null) return ['ok' => false, 'why' => $no];
        if (! isset(Playbooks::usable()[$key])) return ['ok' => false, 'why' => 'اختر كتيّباً من القائمة'];

        // من اختار بيده والنموذجُ يُسأل فقولُه هو الباقي
        return AiPlan::query()->whereKey($p->id)->where('state', 'proposed')->tap(fn ($q) => $by === 'model' ? $q->whereNull('playbook') : $q)->update(self::book($key, $by) + ['updated_at' => now()]) === 1 ? ['ok' => true] : ['ok' => false, 'why' => $by === 'model' ? 'اختير لها كتيّب والنموذج يُسأل، فبقي ما اختير' : 'حُسمت هذه الخطة من قبل'];
    }

    /** @return array{ok:bool, why?:string} */
    public static function drop(User $u, AiPlan $p): array
    {
        if (($no = self::mayNotChange($u, $p) ?? self::closed($p)) !== null) return ['ok' => false, 'why' => $no];

        return AiPlan::query()->whereKey($p->id)->where('state', 'proposed')->update(['state' => 'dropped', 'updated_at' => now()]) === 1 ? ['ok' => true] : ['ok' => false, 'why' => 'حُسمت هذه الخطة من قبل'];
    }

    // ── النموذجُ حين لا تعرف القواعد ──

    /** لماذا لا يُسأل نموذجٌ عن هذا الطلب؟ null = يُسأل. ومرّةً واحدةً لكلِّ طلب */
    public static function cannotAskModel(User $u, AiPlan $p): ?string
    {
        return self::mayNotChange($u, $p) ?? self::closed($p) ?? match (true) {
            $p->playbook !== null => 'للطلب كتيّب',
            $p->model_asked_at !== null => 'سُئل عنه نموذج من قبل. اختر الكتيّب بنفسك',
            ! AskPolicy::canAsk($u) => 'استعمال الذكاء خارج صلاحيتك. اختر الكتيّب بنفسك',
            ! isset(self::companies($u)[$p->company_id]) => 'لا موظف رقمي تُسند إليه عملاً في هذه الشركة',
            HoldBook::on($p->company_id) !== null => 'عمل الموظفين الرقميين موقوف الآن. اختر الكتيّب بنفسك',
            default => Judge::modelWhyNot(),
        };
    }

    /** نداءٌ واحدٌ بحارس الذكاء نفسِه، وصفُّه في الدفتر بغرض `workforce` @return array{ok:bool, why?:string} */
    public static function askModel(User $u, AiPlan $p): array
    {
        if (($no = self::cannotAskModel($u, $p)) !== null) return ['ok' => false, 'why' => $no];
        $profile = Mind::profile();
        $auth = $profile === null ? null : GovernedCompletion::authorize($u, $profile, AiPurposes::WORKFORCE, $p->id);
        if ($profile === null || ! $auth['ok']) return ['ok' => false, 'why' => 'سياسة الذكاء لا تسمح بهذا الطلب. اختر الكتيّب بنفسك'];
        // يُحجز السؤالُ قبل كلفته: ضغطتان معاً نداءٌ واحد
        if (AiPlan::query()->whereKey($p->id)->where('state', 'proposed')->whereNull('model_asked_at')->whereNull('playbook')->update(['model_asked_at' => now(), 'updated_at' => now()]) !== 1) return ['ok' => false, 'why' => 'سُئل عنه نموذج من قبل'];
        hub_audit(self::AUDIT_MODEL, 'ai_workforce', $p->id, (string) $p->company?->name_ar);

        $may = Playbooks::usable();
        $system = 'تختار لطلبٍ كتبه موظفٌ كتيّبَ العمل الذي يناسبه. لا تُجب عن الطلب ولا تكتب شيئاً غير المفتاح. الكتيّبات:' . "\n"
            . implode("\n", array_map(fn (string $k) => "- {$k}: " . $may[$k] . '. ' . Playbooks::all()[$k]['for'], array_keys($may))) . "\n" . 'الشكل: {"playbook":["المفتاح"]}، وإن لم يناسبه واحدٌ منها {"playbook":[]}.';
        $gc = GovernedCompletion::open($profile, ['request_id' => $p->id, 'company_id' => (string) $p->company_id] + $auth['gov'], ['feature' => AiPurposes::WORKFORCE, 'max_calls' => 1, 'max_output' => self::MODEL_OUTPUT])
            ->forCompany((string) $p->company_id)->carrying(Sensitivity::of('tasks', 'title', 'desc'));
        $res = AuditorAi::ask($gc, $system, [$p->request], 'playbook', self::MAX_REQUEST);
        // لم يُرسل شيء (إيقافٌ أو سقفٌ سبقه، أو لم يُفتح اتصال)؟ يبقى السؤالُ له
        if (! $res['ok'] && ! Money::called($p->id)) AiPlan::query()->whereKey($p->id)->update(['model_asked_at' => null]);
        if (! $res['ok']) return ['ok' => false, 'why' => 'لم يُجب النموذج. اختر الكتيّب بنفسك'];
        $key = $res['json']['playbook'][0] ?? null;
        if (count($res['json']['playbook']) !== 1 || ! is_string($key) || ! isset($may[$key])) return ['ok' => false, 'why' => 'لم يجد النموذج كتيّباً يناسبه. اختر بنفسك'];

        return self::choose($u, $p, $key, 'model');
    }

    // ── من يأخذ كلَّ خطوة ──

    /**
     * كلُّ خطوةٍ لمن في شروطه مهارتُها وله أن يقرأ بها الآن، والأخفُّ عملاً أوّلاً.
     *
     * @return list<array{title:string, skill:string, args:array<string, string>, optional:bool, who:?AiDeployment, why:?string}>
     */
    public static function lineup(User $u, AiPlan $p): array
    {
        if ($p->playbook === null) return [];
        $crew = self::crew($u, $p->company_id);
        $ids = $crew->pluck('id')->all();
        $can = $ids === [] ? [] : Judge::many($ids, Acts::DRAFT);
        $busy = AiRun::query()->tap(fn ($q) => $q->whereIn('deployment_id', $ids)->whereIn('state', AiRun::OPEN))->toBase()->selectRaw('deployment_id, COUNT(*) n')->groupBy('deployment_id')->pluck('n', 'deployment_id')->all();
        $out = [];
        foreach (Playbooks::steps($p->playbook) as $s) {
            $has = $crew->filter(fn (AiDeployment $d) => in_array($s['skill'], (array) $d->version?->skills, true));
            $ok = $has->isEmpty() ? [] : Judge::many($has->pluck('id')->all(), Acts::READ, $s['skill']);
            $fit = $has->filter(fn (AiDeployment $d) => $can[$d->id]->ok() && $ok[$d->id]->ok());
            $who = $fit->sortBy(fn (AiDeployment $d) => (int) ($busy[$d->id] ?? 0), SORT_NUMERIC)->values()->all()[0] ?? null;   // الترتيبُ ثابت، ومن تساوى عملُه يسبقُه الأقدم
            if ($who !== null) $busy[$who->id] = 1 + (int) ($busy[$who->id] ?? 0);
            $first = $has->values()->all()[0] ?? null;
            $out[] = $s + ['who' => $who, 'why' => $who !== null ? null : ($first === null ? 'لا موظف رقمي تُسند إليه وفي شروطه «' . Roles::skill($s['skill']) . '»' : $first->name . ': ' . ($can[$first->id]->ok() ? $ok[$first->id]->why : $can[$first->id]->why))];
        }

        return $out;
    }

    /** بصمةُ ما عُرض: من يضغط يُسند ما رآه هو @param list<array<string, mixed>> $lineup */
    private static function seal(AiPlan $p, array $lineup): string
    {
        return hash('sha256', (string) json_encode([$p->id, $p->playbook, array_map(fn (array $s) => [$s['title'], $s['skill'], $s['args'], $s['who']?->id], $lineup)], JSON_UNESCAPED_UNICODE));
    }

    /** لماذا لا تُسند كما هي؟ null = تُسند @param list<array<string, mixed>> $lineup */
    private static function cannotStart(AiPlan $p, array $lineup): ?string
    {
        if ($p->playbook === null) return 'اختر كتيّب العمل أولاً';
        if ($lineup === []) return 'لا أداة تقرأ لهذا العمل بعد: ' . (Playbooks::all()[$p->playbook]['lacks'] ?? '');
        foreach ($lineup as $s) if ($s['who'] === null && ! $s['optional']) return 'خطوة «' . $s['title'] . '» لا تُترك، و' . $s['why'];

        return null;
    }

    /** كلُّ خطوةٍ مهمّةٌ باسم من أسندها، أو لا شيء @return array{ok:bool, why?:string, changed?:bool} */
    public static function give(User $u, AiPlan $p, string $seal, ?string $project = null): array
    {
        if (($no = self::mayNotChange($u, $p)) !== null) return ['ok' => false, 'why' => $no];
        try {
            return self::assign($u, $p, $seal, $project);
        } catch (\DomainException $e) {
            return ['ok' => false, 'why' => $e->getMessage()];
        }
    }

    /** @return array{ok:bool, why?:string, changed?:bool} @throws \DomainException خطوةٌ لم تُسند تُلغي ما قبلها */
    private static function assign(User $u, AiPlan $p, string $seal, ?string $project): array
    {
        return DB::transaction(function () use ($u, $p, $seal, $project) {
            $p = AiPlan::query()->whereKey($p->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if (($no = self::closed($p)) !== null) return ['ok' => false, 'why' => $no];
            $line = self::lineup($u, $p);
            if (($no = self::cannotStart($p, $line)) !== null) return ['ok' => false, 'why' => $no];
            if (! hash_equals(self::seal($p, $line), $seal)) return ['ok' => false, 'changed' => true, 'why' => 'تغيّر من يأخذ الخطوات بعد أن رأيتها. راجعها ثم أسندها'];
            $title = Playbooks::all()[(string) $p->playbook]['title'];
            foreach ($line as $i => $s) {
                $task = null;
                if ($s['who'] !== null) {
                    $r = Orders::give($u, $s['who'], $title . ': ' . $s['title'], 'اكتب في هذه الخطوة وحدها: ' . $s['title'] . ".\n\nالطلب كما كُتب:\n" . $p->request, null, $project);
                    if (! $r['ok'] || ! isset($r['task'])) throw new \DomainException($s['who']->name . ': ' . ($r['why'] ?? 'تعذّر الإسناد'));
                    $task = (string) $r['task']->id;
                }
                AiPlanStep::create(['plan_id' => $p->id, 'position' => $i + 1, 'title' => $s['title'], 'skill' => $s['skill'], 'args' => $s['args'] === [] ? null : $s['args'], 'deployment_id' => $s['who']?->id, 'task_id' => $task, 'why' => $s['why'] === null ? null : mb_substr($s['why'], 0, 300)]);
            }
            $p->forceFill(['state' => 'given', 'given_at' => now()])->save();
            hub_audit(self::AUDIT_GIVE, 'ai_workforce', $p->id, $title, ['after' => ['playbook' => $p->playbook, 'steps' => count($line)]]);

            return ['ok' => true];
        });
    }

    /** ما تبدأ بقراءته مهمّةٌ من خطة: مهارةُ خطوتها وحدَها، لمن أُسندت إليه. null = كأيِّ مهمّة @return list<array{0:string, 1:array<string, string>}>|null */
    public static function readsOf(string $taskId, string $deploymentId): ?array
    {
        $s = self::ready() ? AiPlanStep::query()->where('task_id', $taskId)->where('deployment_id', $deploymentId)->oldest('id')->first() : null;

        return $s === null ? null : [[$s->skill, (array) $s->args]];
    }

    // ── ما يُعرض ──

    /** @return array<string, mixed> */
    public static function show(User $u, AiPlan $p): array
    {
        $read = Playbooks::read($p->request);
        $reads = self::reads($u, $p);
        $open = $p->state === 'proposed';
        $line = $open ? self::lineup($u, $p) : [];
        $mine = self::mayNotChange($u, $p) === null;
        $no = $open ? self::cannotStart($p, $line) : null;
        $book = Playbooks::all()[(string) $p->playbook] ?? null;
        $steps = $open ? array_map(fn (array $s) => ['title' => $s['title'], 'skill' => Roles::skill($s['skill']), 'optional' => $s['optional'], 'name' => $s['who']?->name, 'name_hidden' => false, 'why' => $s['why'], 'round' => null, 'task_id' => null], $line) : self::given($u, $p);

        return ['id' => $p->id, 'request' => $reads ? $p->request : null, 'company' => ['id' => $p->company_id, 'name' => (string) ($p->company?->name_ar ?: $p->company?->name_en)], 'asked_by' => (string) $p->asker?->name, 'at' => $p->created_at?->toIso8601String(),
            'state' => $p->state, 'state_label' => self::STATES[$p->state], 'playbook' => $book === null ? null : ['key' => $p->playbook, 'title' => $book['title'], 'for' => $book['for'], 'chosen_by' => self::CHOSEN[(string) $p->chosen_by] ?? null],
            'among' => $p->playbook === null && $reads ? array_map(fn (string $k) => ['key' => $k, 'title' => Playbooks::all()[$k]['title']], array_values(array_filter($read['among'], fn (string $k) => isset(Playbooks::usable()[$k])))) : [], 'never' => $reads ? $read['never'] : [],
            'steps' => $steps, 'accepted' => count(array_filter($steps, fn (array $s) => ($s['round']['state'] ?? null) === 'accepted')), 'taken' => count(array_filter($steps, fn (array $s) => $s['name'] !== null || $s['name_hidden'])),
            'seal' => $open && $mine && $no === null ? self::seal($p, $line) : null, 'why_not' => $no,
            'can' => ['change' => $open && $mine, 'give' => $open && $mine && $no === null, 'ask_model' => $open && $mine && self::cannotAskModel($u, $p) === null]];
    }

    /** خطواتُها بعد الإسناد: جولةُ كلٍّ منها كما يحقّ لهذا القارئ أن يراها @return list<array<string, mixed>> */
    private static function given(User $u, AiPlan $p): array
    {
        $names = AiDeployment::query()->tap(fn ($q) => $q->whereIn('id', $p->steps->pluck('deployment_id')->filter()->values()))->oldest('id')->get()
            ->reject(fn (AiDeployment $d) => Board::hides($u, $d))->pluck('name', 'id');

        return array_values($p->steps->map(function (AiPlanStep $s) use ($u, $names): array {
            $r = $s->task_id === null ? null : Board::ofTask($u, $s->task_id)[0] ?? null;

            return ['title' => $s->title, 'skill' => Roles::skill($s->skill), 'optional' => $s->task_id === null, 'name' => $s->deployment_id === null ? null : ($names[$s->deployment_id] ?? null), 'name_hidden' => $s->deployment_id !== null && ! isset($names[$s->deployment_id]), 'why' => $s->why, 'round' => $r, 'task_id' => $r === null ? null : $r['task_id']];
        })->all());
    }
}
