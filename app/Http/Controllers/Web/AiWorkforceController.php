<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiHold;
use App\Models\AiOffice;
use App\Models\AiPlan;
use App\Models\AiRun;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Day;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Mandates;
use App\Support\Ai\Workforce\Offices;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Playbooks;
use App\Support\Ai\Workforce\Quality;
use App\Support\Ai\Workforce\Roles;
use App\Support\Ai\Workforce\Staff;
use App\Support\Ai\Workforce\Trial;
use App\Support\Ai\Workforce\TrialDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** **«الموظفون الرقميون» في مركز الذكاء.** كلُّ قرارٍ في `Support\Ai\Workforce`، وهنا البابُ والردّ */
class AiWorkforceController extends Controller
{
    private function user(): User
    {
        $u = auth()->user();
        abort_unless($u instanceof User && Door::open($u), 403, 'هذا القسم لمن يطّلع على مركز الذكاء أو يُسأل عن موظف رقمي');

        return $u;
    }

    private function one(User $u, string $id): AiDeployment
    {
        return Staff::find($u, $id) ?? abort(404);
    }

    /** @param array{ok:bool, why?:string} $r */
    private function said(array $r, string $ok, ?string $to = null): RedirectResponse
    {
        $back = $to !== null && $r['ok'] ? redirect($to) : back();

        return $r['ok'] ? $back->with('ok', $ok) : $back->withInput()->with('err', $r['why'] ?? 'تعذّر ذلك');
    }

    public function index()
    {
        $u = $this->user();
        $companies = Staff::companies($u);
        $company = (string) old('company', (string) array_key_first($companies));

        $key = (string) old('role', is_string($asked = request()->query('role')) ? $asked : '');

        return view('ai.workforce', ['sections' => AiAccess::sections($u), 'section' => 'workforce', 'companies' => $companies, 'roles' => Roles::usable(), 'rolesOff' => Roles::off(), 'roleKey' => $key, 'role' => Roles::get($key),
            'people' => $companies === [] ? [] : array_map(fn (string $id) => Staff::people($id), array_combine(array_keys($companies), array_keys($companies))), 'heads' => $companies === [] || ! Offices::ready() ? [] : array_map(fn (string $id) => Offices::people($id), array_combine(array_keys($companies), array_keys($companies))), 'company' => $company, 'model' => Judge::modelWhyNot(), 'planIn' => Plans::companies($u), 'plans' => Plans::recent($u), 'month' => \App\Support\Ai\Workforce\Costs::month($u)] + $this->day($u) + Board::overview($u));
    }

    /** المتابعةُ والبحث في الصفحة نفسِها: `?day` و`?list` و`?who` و`?q` @return array<string, mixed> */
    private function day(User $u): array
    {
        $seen = Staff::visible($u);
        $day = Day::of($u, $seen, Day::read(request()->query('day')));
        $list = request()->query('list');
        $who = request()->query('who');
        $list = is_string($list) && isset($day['lists'][$list]) ? $list : null;
        $of = is_string($who) ? $seen->firstWhere('id', $who) : null;
        $rows = $list === null ? [] : array_values(array_filter($day['lists'][$list]['rows'], fn (array $r) => $of === null || $r['deployment_id'] === $of->id));

        return ['track' => $day, 'list' => $list, 'listOf' => $of?->name, 'listRows' => $rows, 'found' => Day::search($u, $seen, request()->query('q'))];
    }

    public function show(string $deployment)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);

        $try = TrialDesk::mayNot($u, $d) === null && $d->state === 'active';

        return view('ai.workforce_show', ['mandate' => Mandates::show($u, $d), 'quality' => Quality::of($d->id), 'trial' => TrialDesk::last($d), 'canTry' => $try, 'tryNo' => $try ? Trial::whyNot($d) : null,
            'sections' => AiAccess::sections($u), 'section' => 'workforce', 'd' => $d, 'c' => Board::card($u, $d), 'role' => Roles::get($d->role_key),
            'inForce' => $d->version === null ? null : Board::terms($d->version), 'draft' => Board::draft($u, $d),
            'past' => $d->versions()->with('responsible')->whereIn('state', ['approved', 'rejected'])->when($d->version_id, fn ($q, $id) => $q->whereKeyNot($id))->limit(10)->get()->map(Board::terms(...))->all(),
            'runs' => Board::recent($u, $d), 'desks' => Door::manages($u, $d->company_id) ? Offices::visible($u)->where('company_id', $d->company_id)->pluck('name', 'id')->all() : [],
            'people' => Door::manages($u, $d->company_id) ? Staff::people($d->company_id) : [], 'model' => Judge::modelWhyNot(), 'levels' => Acts::LEVEL_WORDS, 'projects' => Orders::projects($u, $d), 'needsProject' => Orders::needsProject()]);
    }

    public function store(Request $r)
    {
        $u = $this->user();
        if (($no = Staff::mayNotCreate($u, $r->all())) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($resp = hub_require_stepup()) return $resp;
        $res = Staff::create($u, $r->all());

        return $this->said($res, 'كُتبت شروطه. يبدأ العمل حين يعتمدها غيرُ كاتبها.', isset($res['deployment']) ? route('ai.workforce.show', $res['deployment']->id) : null);
    }

    public function terms(Request $r, string $deployment)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        if (($no = Staff::cannotWrite($u, $d)) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($resp = hub_require_stepup()) return $resp;

        $was = $d->versions()->where('state', 'draft')->exists();

        return $this->said(Staff::draft($u, $d, $r->all()), ($was ? 'عُدّلت النسخة التي تنتظر الاعتماد' : 'كُتبت نسخة جديدة تنتظر الاعتماد') . ($d->version_id === null ? '.' : '، والسارية باقية حتى تُعتمد.'));
    }

    public function decide(Request $r, string $deployment, string $version)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        $v = AiDeploymentVersion::query()->where('deployment_id', $d->id)->whereKey($version)->firstOrFail();
        if (($no = Staff::cannotDecide($u, $d, $v)) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($r->input('decision') === 'reject') return $this->said(Staff::reject($u, $d, $v, (string) $r->input('why')), 'رُفضت النسخة.');
        if ($resp = hub_require_stepup()) return $resp;

        return $this->said(Staff::approve($u, $d, $v, (string) $r->input('seal')), 'اعتُمدت الشروط، وهي السارية من الآن.');
    }

    public function retire(Request $r, string $deployment)
    {
        $u = $this->user();

        return $this->said(Staff::retire($u, $this->one($u, $deployment), (string) $r->input('why')), 'انتهى عمله. بقي سجلّه، ومهامّه المفتوحة تُسحب من صفحاتها.');
    }

    public function give(Request $r, string $deployment)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        abort_if(($no = Orders::mayNotAssign($u)) !== null, 403, (string) $no);
        $res = Orders::place($u, $d, $r->validate(Orders::rules($u, $d, ! $r->filled('task')), Orders::SAYS, Orders::NAMES));

        return $this->said($res, 'أُسندت إليه المهمة، ويبدأ خلال دقيقة أو دقيقتين.', isset($res['task']) ? route('m.show', ['tasks', $res['task']->id]) : null);
    }

    public function hold(Request $r)
    {
        $u = $this->user();
        $scope = is_string($r->input('scope')) ? $r->input('scope') : '';
        $d = $scope === 'deployment' ? $this->one($u, (string) $r->input('deployment')) : null;

        $o = $scope === 'office' ? $this->office($u, (string) $r->input('office')) : null;

        return $this->said(HoldBook::place($u, $scope, (string) $r->input('why'), $r->filled('company') ? (string) $r->input('company') : null, $d, $o), 'أُوقف. لا خطوة بعد الجارية الآن.');
    }

    public function lift(Request $r, string $hold)
    {
        $u = $this->user();

        return $this->said(HoldBook::lift($u, AiHold::query()->findOrFail($hold), (string) $r->input('why')), 'رُفع الإيقاف، ويُكمل ما وقف من مكانه.');
    }

    // ── المكاتب (E-002) ──

    private function office(User $u, string $id): AiOffice
    {
        return Offices::find($u, $id) ?? abort(404);
    }

    public function officeOpen(Request $r)
    {
        $u = $this->user();
        if (($no = Offices::mayNotOpen($u, $r->all())) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($resp = hub_require_stepup()) return $resp;

        return $this->said(Offices::open($u, $r->all()), 'فُتح المكتب، وعلم مسؤوله.');
    }

    public function officeChange(Request $r, string $office)
    {
        $u = $this->user();
        $o = $this->office($u, $office);
        if (($no = Offices::mayNotChange($u, $o)) !== null) return $this->said(['ok' => false, 'why' => $no], '');
        if ($resp = hub_require_stepup()) return $resp;

        return $this->said(Offices::change($u, $o, $r->all()), 'حُفظ المكتب.');
    }

    public function officeClose(Request $r, string $office)
    {
        $u = $this->user();

        return $this->said(Offices::close($u, $this->office($u, $office), (string) $r->input('why')), 'أُغلق المكتب.');
    }

    public function move(Request $r, string $deployment)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        if (! Door::manages($u, (string) $d->company_id)) return $this->said(['ok' => false, 'why' => 'لا تملك نقله'], '');
        if ($resp = hub_require_stepup()) return $resp;   // مسؤولُ المكتب يرى كلفتَه وعملَه

        return $this->said(Offices::move($u, $d, $r->filled('office') ? (string) $r->input('office') : null), 'نُقل.');
    }

    // ── طلبٌ يُقسم على عدّة موظفين رقميين (C-060) ──

    private function found(User $u, string $id): AiPlan
    {
        return Plans::find($u, $id) ?? abort(404);
    }

    public function plan(string $plan)
    {
        $u = $this->user();
        $p = $this->found($u, $plan);
        $d = AiDeployment::query()->where('company_id', $p->company_id)->oldest('id')->first();

        return view('ai.workforce_plan', ['sections' => AiAccess::sections($u), 'section' => 'workforce', 'p' => Plans::show($u, $p), 'books' => Playbooks::usable(), 'projects' => $d === null ? [] : Orders::projects($u, $d), 'needsProject' => Orders::needsProject()]);
    }

    public function planAsk(Request $r)
    {
        $u = $this->user();
        abort_if(($no = Orders::mayNotAssign($u)) !== null, 403, (string) $no);
        $res = Plans::propose($u, (string) $r->input('company'), (string) $r->input('request'));

        return $this->said($res, 'هذه خطته. راجعها ثم أسندها.', isset($res['plan']) ? route('ai.workforce.plans.show', $res['plan']->id) : null);
    }

    public function planChoose(Request $r, string $plan)
    {
        $u = $this->user();

        return $this->said(Plans::choose($u, $this->found($u, $plan), (string) $r->input('playbook')), 'هذه خطته. راجعها ثم أسندها.');
    }

    public function planModel(string $plan)
    {
        $u = $this->user();

        return $this->said(Plans::askModel($u, $this->found($u, $plan)), 'اقترح النموذج هذا الكتيّب. راجعه، ولك أن تغيّره.');
    }

    public function planGive(Request $r, string $plan)
    {
        $u = $this->user();
        $p = $this->found($u, $plan);
        $d = AiDeployment::query()->where('company_id', $p->company_id)->oldest('id')->first();
        $in = $r->validate(['seal' => ['required', 'string', 'size:64'], 'project' => $d === null ? ['nullable'] : Orders::rules($u, $d, true)['project']], ['seal.required' => 'افتح الخطة ثم أسندها'] + Orders::SAYS, Orders::NAMES);

        return $this->said(Plans::give($u, $p, $in['seal'], $in['project'] ?? null), 'أُسندت الخطوات، ويبدأ العمل خلال دقيقة أو دقيقتين.');
    }

    public function planDrop(string $plan)
    {
        $u = $this->user();

        return $this->said(Plans::drop($u, $this->found($u, $plan)), 'تُركت الخطة ولم يُسند شيء.', route('ai.workforce'));
    }

    // ── من صفحة المهمّة: لا يُشترط بابُ القسم، بل رؤيةُ المهمّة والمسودة (`Drafts`) ──

    private function run(string $run): AiRun
    {
        return AiRun::query()->with('deployment')->findOrFail($run);
    }

    private function person(): User
    {
        $u = auth()->user();
        abort_if(! $u instanceof User || hub_is_client($u), 404);

        return $u;
    }

    public function accept(string $run)
    {
        return $this->said(Orders::accept($this->person(), $this->run($run)), 'قُبلت المسودة واكتملت المهمة.');
    }

    public function giveBack(Request $r, string $run)
    {
        return $this->said(Orders::giveBack($this->person(), $this->run($run), (string) $r->input('why'), is_string($r->input('fault')) ? $r->input('fault') : null), 'أُعيدت إليه بسببك، ويكتب غيرها.');
    }

    public function again(string $run)
    {
        return $this->said(Orders::again($this->person(), $this->run($run)), 'عاد إلى الصف.');
    }

    public function take(string $task)
    {
        return $this->said(Orders::take($this->person(), $task), 'سُحبت المهمة منه، وهي الآن بلا مسؤول.');
    }
}
