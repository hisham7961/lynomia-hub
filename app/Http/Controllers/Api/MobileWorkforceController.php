<?php

namespace App\Http\Controllers\Api;

use App\Models\AiDeploymentVersion;
use App\Models\AiHold;
use App\Models\AiPlan;
use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\AiVoice;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Day;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\FollowUp;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Mandates;
use App\Support\Ai\Workforce\OfficeKnowledge;
use App\Support\Ai\Workforce\Offices;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Playbooks;
use App\Support\Ai\Workforce\Quality;
use App\Support\Ai\Workforce\Reviews;
use App\Support\Ai\Workforce\SkillBook;
use App\Support\Ai\Workforce\Staff;
use App\Support\Ai\Workforce\TrialDesk;
use App\Support\Ai\Workforce\Voices;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * الموظفون الرقميون على الجوال: يقرأ ما تعرضه الشاشة (`Board`)، ويفعل ما تفعله بالخدمة نفسِها. الشروطُ تُكتب على الويب، وتُقرأ وتُعتمد من هنا.
 * والردُّ بكوده: 404 لما لا يراه، و403 لما ليس له أن يفعله، و422 لما لا يصحّ الآن.
 */
class MobileWorkforceController extends MobileWorkflowController
{
    /** غرضُ التصعيد لاعتماد الشروط أو رفضها، كما تطلبه شاشتُها في الويب */
    public const STEPUP_TERMS = 'action:workforce:terms';

    private const NAMES = ['scope' => 'نطاق الإيقاف', 'deployment' => 'الموظف الرقمي', 'company' => 'الشركة', 'office' => 'المكتب', 'why' => 'السبب', 'decision' => 'القرار', 'seal' => 'بصمة الشروط'];

    private const SAYS = ['deployment.required_if' => 'اختر الموظف الرقمي', 'company.required_if' => 'اختر الشركة', 'office.required_if' => 'اختر المكتب', 'why.required' => 'اكتب السبب', 'why.required_if' => 'اكتب سبب الرفض', 'seal.required_if' => 'اقرأ الشروط ثم اعتمدها'];

    private function door(Request $r, bool $section = true): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return ! $section || Door::open($r->user()) ? null : Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
    }

    private static function gone(): Response
    {
        return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
    }

    /** `GET ops/workforce` */
    public function overview(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->ok(Board::overview($r->user()) + ['plans' => Plans::recent($r->user()), 'plan_in' => self::pairs(Plans::companies($r->user())), 'not_working' => Judge::modelWhyNot()]);
    }

    /** `GET ops/workforce/day` ?day=YYYY-MM-DD&q= : القوائمُ بأعدادها، والبحث */
    public function day(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $seen = Staff::visible($r->user());

        return $this->ok(Day::of($r->user(), $seen, Day::read($r->query('day'))) + ['found' => Day::search($r->user(), $seen, $r->query('q'))]);
    }

    /** `GET ops/workforce/{deployment}` */
    public function employee(Request $r, string $deployment): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $u = $r->user();
        $d = Staff::find($u, $deployment);
        if ($d === null) return self::gone();

        $card = Board::card($u, $d);

        return $this->ok(['employee' => $card, 'terms' => $d->version === null ? null : Board::terms($d->version), 'draft' => Board::draft($u, $d), 'not_working' => Judge::modelWhyNot(),
            'give' => $card['can']['give'] ? ['needs_project' => Orders::needsProject(), 'projects' => self::pairs(Orders::projects($u, $d))] : null,
            'runs' => Board::recent($u, $d), 'quality' => Quality::of($d->id), 'trial' => TrialDesk::last($d), 'mandate' => Mandates::show($u, $d)]);
    }

    /** `GET ops/workforce/voices/{module}/{record}` — آراؤهم في قرارٍ أو أوراقُهم لاجتماع. بابُه السجلُّ لا القسم */
    public function voices(Request $r, string $module, string $record): Response
    {
        if ($deny = $this->door($r, false)) return $deny;
        $row = Voices::record($r->user(), $module, $record);

        return $row === null ? self::gone() : $this->ok(self::said($r->user(), $module, $row));
    }

    /** @return array<string, mixed> */
    private static function said(User $u, string $module, \Illuminate\Database\Eloquent\Model $row): array
    {
        $p = Voices::page($u, $module, $row) ?? ['voices' => [], 'who' => [], 'projects' => [], 'needs_project' => false, 'why' => null];

        return ['voices' => array_map(fn (array $v) => ['round' => self::round($v['run'])] + array_diff_key($v, ['run' => 1, 'round' => 1]) + ['case_round' => $v['round']], $p['voices']), 'who' => self::pairs($p['who']), 'projects' => self::pairs($p['projects'])] + $p;
    }

    /** `POST ops/workforce/voices/{module}/{record}` {employees[], cap, question, project} */
    public function voicesAsk(Request $r, string $module, string $record): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $module, $record): Response {
            $u = $r->user();
            $row = Voices::record($u, $module, $record);
            if ($row === null) return self::gone();
            $res = Voices::ask($u, $module, $row, $r->only(['employees', 'cap', 'question', 'project']));

            return $res['ok'] ? $this->ok(self::said($u, $module, $row)) : self::refused($res);
        });
    }

    /** `POST ops/workforce/voices/{voice}/adopt` {key} — سطرٌ من ورقةٍ يقرّه إنسانٌ قراراً باسمه */
    public function voiceAdopt(Request $r, string $voice): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $voice): Response {
            $u = $r->user();
            $v = Voices::ready() ? AiVoice::query()->find($voice) : null;
            $row = $v === null ? null : Voices::record($u, $v->module, $v->record_id);
            if ($v === null || $row === null) return self::gone();
            if (($no = Voices::mayNotAdopt($u)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            $res = Voices::adopt($u, $v, is_string($r->input('key')) ? $r->input('key') : '');

            return $res['ok'] ? $this->ok(self::said($u, $v->module, $row)) : self::refused($res);
        });
    }

    /** `POST ops/workforce/{deployment}/mandate/withdraw` {why} — يسحبه المالكُ في الحال، ويُكتب على الويب */
    public function mandateWithdraw(Request $r, string $deployment): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r, $deployment): Response {
            $u = $r->user();
            $d = Staff::find($u, $deployment);
            if ($d === null) return self::gone();
            if (($no = Mandates::mayNotWrite($u)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            $res = Mandates::withdraw($u, $d, is_string($r->input('why')) ? $r->input('why') : '');

            return $res['ok'] ? $this->ok(['mandate' => Mandates::show($u, $d)]) : self::refused($res);
        });
    }

    /** `GET ops/workforce/tasks/{task}` — جولاتُه على مهمّةٍ يراها القارئ. بابُها المهمّةُ لا القسم */
    public function task(Request $r, string $task): Response
    {
        if ($deny = $this->door($r, false)) return $deny;
        $u = $r->user();
        $t = Drafts::task($u, $task);

        return $t === null ? self::gone() : $this->ok(self::work($u, $t));
    }

    /** مهمّةٌ وجولاتُه عليها، وأللقارئ أن يسحبها منه أو يُسندها إلى موظفٍ رقمي @return array<string, mixed> */
    private static function work(User $u, Task $t): array
    {
        $p = Board::panel($u, $t);

        return ['task' => ['id' => (string) $t->id, 'title' => (string) $t->title, 'status' => (string) $t->status, 'digital' => Board::digital($u, $t)], 'rounds' => array_map(self::round(...), $p['runs']), 'can_take' => $p['take'], 'give_to' => self::pairs($p['who'])];
    }

    /** @param array<string, string> $of @return list<array{id: string, name: string}> */
    private static function pairs(array $of): array
    {
        return array_map(fn ($id, string $n) => ['id' => (string) $id, 'name' => $n], array_keys($of), array_values($of));
    }

    /** ما لا يصحّ الآن، بكلام الخدمة @param array{ok:bool, why?:string} $res */
    private static function refused(array $res): Response
    {
        return Api::error(Api::VALIDATION_FAILED, 422, (string) ($res['why'] ?? 'تعذّر ذلك'));
    }

    /**
     * `POST ops/workforce/{deployment}/terms/{terms_id}` {decision: approve|reject, seal, why} — خلف تأكيد الهوية، ولا تُطلب كلمةُ مرورِ من لا
     * يحسمها (403) ولا على نسخةٍ حُسمت (422). وما تغيّر بعد أن قُرئ `VERSION_CONFLICT`
     */
    public function terms(Request $r, string $deployment, string $termsId): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        // بابُ القسم داخلَ عدم التكرار: من رفض شروطاً سُمّي فيها وحدَها لا يبقى له بابُه، والإعادةُ تعيد له جوابَه
        return $this->idempotent($r, function () use ($r, $deployment, $termsId): Response {
            if ($deny = $this->door($r)) return $deny;
            $u = $r->user();
            $d = Staff::find($u, $deployment);
            $v = $d === null ? null : AiDeploymentVersion::query()->where('deployment_id', $d->id)->find($termsId);
            if ($d === null || $v === null) return self::gone();
            if (($no = Staff::mayNotDecide($u, $d, $v)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            if (($no = Staff::cannotDecide($u, $d, $v)) !== null) return self::refused(['ok' => false, 'why' => $no]);
            $in = $r->validate(['decision' => ['required', 'string', 'in:approve,reject'], 'seal' => ['required_if:decision,approve', 'nullable', 'string', 'max:128'], 'why' => ['required_if:decision,reject', 'nullable', 'string', 'max:300']], self::SAYS, self::NAMES);
            if ($resp = $this->requireStepUp($r, self::STEPUP_TERMS)) return $resp;
            $res = $in['decision'] === 'approve' ? Staff::approve($u, $d, $v, (string) $in['seal']) : Staff::reject($u, $d, $v, (string) $in['why']);
            if (! $res['ok']) return empty($res['changed']) ? self::refused($res) : Api::error(Api::VERSION_CONFLICT, 409, (string) ($res['why'] ?? ''));
            $d = Staff::find($u, $deployment);

            return $this->ok(['terms' => Board::terms($v->fresh(['responsible'])), 'employee' => $d === null ? null : Board::card($u, $d)]);
        });
    }

    /** `POST ops/workforce/{deployment}/tasks` {title, what, due, project} لعملٍ جديد، أو {task} لمهمّةٍ قائمة */
    public function give(Request $r, string $deployment): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r, $deployment): Response {
            $u = $r->user();
            $d = Staff::find($u, $deployment);
            if ($d === null) return self::gone();
            $new = ! $r->filled('task');
            if (($no = Orders::mayNotGive($u, $d, $new)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            $in = $r->validate(Orders::rules($u, $d, $new), Orders::SAYS, Orders::NAMES);
            $res = Orders::place($u, $d, $in);

            return $res['ok'] ? $this->ok(self::work($u, $res['task'] ?? Task::query()->findOrFail($in['task'])), 201) : self::refused($res);
        });
    }

    // ── طلبٌ يُقسم على عدّة موظفين رقميين ──

    /** @return array<string, mixed> */
    private static function planned(User $u, AiPlan $p): array
    {
        $x = Plans::show($u, $p);
        $x['steps'] = array_map(fn (array $s) => ['round' => $s['round'] === null ? null : self::round($s['round'])] + $s, $x['steps']);
        $d = \App\Models\AiDeployment::query()->where('company_id', $p->company_id)->oldest('id')->first();

        return ['plan' => $x, 'playbooks' => array_map(fn (string $k, string $t) => ['key' => $k, 'title' => $t], array_keys(Playbooks::usable()), array_values(Playbooks::usable())),
            'needs_project' => Orders::needsProject(), 'projects' => $x['can']['give'] && $d !== null ? self::pairs(Orders::projects($u, $d)) : []];
    }

    /** `GET ops/workforce/plans/{plan}` */
    public function plan(Request $r, string $plan): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $p = Plans::find($r->user(), $plan);

        return $p === null ? self::gone() : $this->ok(self::planned($r->user(), $p));
    }

    /** `POST ops/workforce/plans` {company, request} */
    public function planAsk(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            $u = $r->user();
            $in = $r->validate(['company' => ['required', 'uuid'], 'request' => ['required', 'string', 'max:' . Plans::MAX_REQUEST]], [], ['request' => 'المطلوب', 'company' => 'الشركة']);
            if (! isset(Plans::companies($u)[$in['company']])) return Api::error(Api::FORBIDDEN, 403, 'لا موظف رقمي تُسند إليه عملاً في هذه الشركة');
            $res = Plans::propose($u, $in['company'], $in['request']);

            return $res['ok'] && isset($res['plan']) ? $this->ok(self::planned($u, $res['plan']->load(['steps', 'company'])), 201) : self::refused($res);
        });
    }

    /** `POST ops/workforce/plans/{plan}/{do}`: playbook {playbook} · model · give {seal, project} · drop */
    public function planDo(Request $r, string $plan, string $do): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r, $plan, $do): Response {
            $u = $r->user();
            $p = Plans::find($u, $plan);
            if ($p === null) return self::gone();
            if (($no = Plans::mayNotChange($u, $p)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            $res = match ($do) {
                'playbook' => Plans::choose($u, $p, (string) $r->validate(['playbook' => ['required', 'string', 'max:40']], [], ['playbook' => 'كتيّب العمل'])['playbook']),
                'model' => Plans::askModel($u, $p),
                'give' => Plans::give($u, $p, (string) $r->validate(['seal' => ['required', 'string', 'size:64'], 'project' => ['nullable', 'uuid']])['seal'], $this->projectOf($r, $u, $p)),
                default => Plans::drop($u, $p),
            };
            if (! $res['ok']) return empty($res['changed']) ? self::refused($res) : Api::error(Api::VERSION_CONFLICT, 409, (string) ($res['why'] ?? ''));

            return $this->ok(self::planned($u, $p->fresh(['steps', 'company']) ?? $p));
        });
    }

    private function projectOf(Request $r, User $u, AiPlan $p): ?string
    {
        $d = \App\Models\AiDeployment::query()->where('company_id', $p->company_id)->oldest('id')->first();

        return $d === null ? null : ($r->validate(['project' => Orders::rules($u, $d, true)['project']], Orders::SAYS, Orders::NAMES)['project'] ?? null);
    }

    /** `POST ops/workforce/tasks/{task}/take` — تعود المهمّةُ إلى البشر */
    public function take(Request $r, string $task): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $task): Response {
            $u = $r->user();
            $t = Drafts::task($u, $task);
            if ($t === null) return self::gone();
            if (($no = Orders::mayNotTake($u, $t)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            $res = Orders::take($u, $task);

            return $res['ok'] ? $this->ok(self::work($u, $t->refresh())) : self::refused($res);
        });
    }

    /** بلا روابطِ شاشاتِ الويب @param array<string, mixed> $x @return array<string, mixed> */
    private static function round(array $x): array
    {
        return ['sources' => array_map(fn (array $s) => ['n' => $s['n'], 'label' => $s['label']], $x['sources'])] + $x;
    }

    /** `POST ops/workforce/holds` {scope, deployment|company, why} */
    public function hold(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            $u = $r->user();
            $in = $r->validate(['scope' => ['required', 'string', 'in:' . implode(',', array_keys(HoldBook::SCOPES))], 'deployment' => ['nullable', 'required_if:scope,deployment', 'string', 'max:36'], 'office' => ['nullable', 'required_if:scope,office', 'string', 'max:36'],
                'company' => ['nullable', 'required_if:scope,company', 'string', 'max:36'], 'why' => ['required', 'string', 'max:300']], self::SAYS, self::NAMES);
            $d = $in['scope'] === 'deployment' ? Staff::find($u, $in['deployment']) : null;
            $o = $in['scope'] === 'office' ? Offices::find($u, $in['office']) : null;
            if (($in['scope'] === 'deployment' && $d === null) || ($in['scope'] === 'office' && $o === null)) return self::gone();
            if (! HoldBook::mayPlace($u, $in['scope'], $in['company'] ?? null, $d, $o)) return Api::error(Api::FORBIDDEN, 403, 'لا تملك هذا الإيقاف');
            $res = HoldBook::place($u, $in['scope'], $in['why'], $in['company'] ?? null, $d, $o);

            return $res['ok'] && isset($res['hold']) ? $this->ok(['hold' => Board::hold($u, $res['hold']->fresh())], 201) : self::refused($res);
        });
    }

    /** `POST ops/workforce/holds/{hold}/lift` {why} */
    public function lift(Request $r, string $hold): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r, $hold): Response {
            $u = $r->user();
            $h = AiHold::query()->find($hold);
            if ($h === null || ! HoldBook::mayLift($u, $h)) return self::gone();
            $res = HoldBook::lift($u, $h, (string) $r->validate(['why' => ['required', 'string', 'max:300']], self::SAYS, self::NAMES)['why']);

            return $res['ok'] ? $this->ok(['lifted' => true]) : self::refused($res);
        });
    }

    /** `POST ops/workforce/runs/{run}/accept` */
    public function accept(Request $r, string $run): Response
    {
        return $this->decide($r, $run, fn ($u, AiRun $x) => Orders::accept($u, $x));
    }

    /** `POST ops/workforce/runs/{run}/return` {why} */
    public function giveBack(Request $r, string $run): Response
    {
        return $this->decide($r, $run, fn ($u, AiRun $x) => Orders::giveBack($u, $x, (string) $r->validate(['why' => ['required', 'string', 'max:1000'], 'fault' => ['nullable', 'string', 'in:' . implode(',', array_keys(Reviews::FAULTS))]], ['why.required' => 'اكتب ما ينقصها ليُصلحه'], ['why' => 'ما ينقصها', 'fault' => 'نوع العيب'])['why'], $r->input('fault')));
    }

    /** `POST ops/workforce/runs/{run}/review` {verdict, fault, note} — مراجعةُ من لا يدَ له فيها */
    public function review(Request $r, string $run): Response
    {
        if ($deny = $this->door($r, false)) return $deny;
        $u = $r->user();
        $x = AiRun::query()->with('deployment')->find($run);
        if ($x === null || Drafts::task($u, $x->task_id) === null) return self::gone();
        if (($no = Reviews::mayNotReview($u, $x)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
        $in = $r->validate(['verdict' => ['required', 'in:' . implode(',', array_keys(Reviews::VERDICTS))], 'fault' => ['nullable', 'string'], 'note' => ['nullable', 'string', 'max:1000']], [], ['verdict' => 'نتيجة المراجعة', 'fault' => 'نوع العيب', 'note' => 'الملاحظة']);
        $res = Reviews::write($u, $x, (string) $in['verdict'], $in['fault'] ?? null, (string) ($in['note'] ?? ''));

        return $res['ok'] ? $this->ok(['round' => self::round(Board::run($u, $x->fresh(['deployment'])))]) : self::refused($res);
    }

    /** `GET ops/workforce/learning` ?company= : المهاراتُ والمعرفةُ المعتمدة في شركة. تُكتب على الويب */
    public function learning(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $u = $r->user();
        $seen = Staff::visible($u);
        $all = SkillBook::companies($u, $seen);
        $co = is_string($r->query('company')) && isset($all[$r->query('company')]) ? $r->query('company') : (string) array_key_first($all);

        return $this->ok(['companies' => self::pairs($all), 'company' => $co === '' ? null : $co, 'skills' => $co === '' ? [] : SkillBook::of($u, $co, $seen), 'knowledge' => $co === '' ? [] : OfficeKnowledge::of($u, $co),
            'web_url' => route('ai.workforce.skills', $co === '' ? [] : ['company' => $co], false), 'knowledge_web_url' => route('ai.workforce.knowledge', $co === '' ? [] : ['company' => $co], false)]);
    }

    /** `POST ops/workforce/runs/{run}/again` — ما توقّف يعود إلى الصفّ */
    public function again(Request $r, string $run): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $run): Response {
            $u = $r->user();
            $x = AiRun::query()->with('deployment')->find($run);
            // يعرف به من يرى مهمّتَه أو يرى الموظفَ نفسَه
            if ($x === null || (Drafts::task($u, $x->task_id) === null && Staff::find($u, $x->deployment_id) === null)) return self::gone();
            if (($no = Orders::mayNotRestart($u, $x)) !== null) return Api::error(Api::FORBIDDEN, 403, $no);
            $res = Orders::again($u, $x);

            return $res['ok'] ? $this->ok(['round' => self::round(Board::run($u, $x->fresh(['deployment'])))]) : self::refused($res);
        });
    }

    /** `POST ops/workforce/runs/{run}/followup` — تُفتح مهمّةُ المتابعة التي اقترحها، ولا يُحسم بها أمرُ المسودة */
    public function followUp(Request $r, string $run): Response
    {
        return $this->judge($r, $run, fn (User $u, AiProposal $p) => ProposalService::apply($u, $p));
    }

    /** `POST ops/workforce/runs/{run}/followup/reject` {reason} */
    public function followUpReject(Request $r, string $run): Response
    {
        return $this->judge($r, $run, fn (User $u, AiProposal $p) => ProposalService::reject($u, $p, (string) $r->validate(['reason' => ['required', 'string', 'max:290']], ['reason.required' => 'اكتب سببَ الرفض'], ['reason' => 'السبب'])['reason']));
    }

    /** @param \Closure(User, AiProposal): array{ok:bool, why?:string} $do */
    private function judge(Request $r, string $run, \Closure $do): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $run, $do): Response {
            $u = $r->user();
            $x = AiRun::query()->with('deployment')->find($run);
            if ($x === null || ! Drafts::readable($u, $x)) return self::gone();   // الاقتراحُ يُقرأ مع مسودته وحدَها
            if (! FollowUp::may($u)) return Api::error(Api::FORBIDDEN, 403, 'المتابعة مهمة جديدة، وليس لك إنشاء المهام مباشرة');
            $p = FollowUp::openOf($x);
            $res = $p === null ? ['ok' => false, 'why' => 'لا اقتراح ينتظر حكماً في هذه الجولة'] : $do($u, $p);

            return $res['ok'] ? $this->ok(['round' => self::round(Board::run($u, $x->fresh(['deployment'])))]) : self::refused($res);
        });
    }

    /** @param \Closure(User, AiRun): array{ok:bool, why?:string} $do */
    private function decide(Request $r, string $run, \Closure $do): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $run, $do): Response {
            $u = $r->user();
            $x = AiRun::query()->with('deployment')->find($run);
            if ($x === null || ! Drafts::readable($u, $x)) return self::gone();   // لا فرقَ بين ما ليس له وما لا وجودَ له
            if (Drafts::cannotDecide($u, $x) !== null) return Api::error(Api::FORBIDDEN, 403, (string) Drafts::cannotDecide($u, $x));
            $res = $do($u, $x);

            return $res['ok'] ? $this->ok(['round' => self::round(Board::run($u, $x->fresh(['deployment'])))]) : self::refused($res);
        });
    }
}
