<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiHold;
use App\Models\AiRun;
use App\Models\Project;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Roles;
use App\Support\Ai\Workforce\Staff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

        return view('ai.workforce', ['sections' => AiAccess::sections($u), 'section' => 'workforce', 'companies' => $companies, 'roles' => Roles::ALL,
            'people' => $companies === [] ? [] : array_map(fn (string $id) => Staff::people($id), array_combine(array_keys($companies), array_keys($companies))), 'company' => $company, 'model' => Judge::modelWhyNot()] + Board::overview($u));
    }

    public function show(string $deployment)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        $draft = AiDeploymentVersion::query()->with('responsible')->where('deployment_id', $d->id)->where('state', 'draft')->latest('number')->first();

        return view('ai.workforce_show', ['sections' => AiAccess::sections($u), 'section' => 'workforce', 'd' => $d, 'c' => Board::card($u, $d), 'role' => Roles::get($d->role_key),
            'inForce' => $d->version === null ? null : Board::terms($d->version), 'draft' => $draft === null ? null : Board::terms($draft) + ['no' => Staff::cannotDecide($u, $d, $draft)],
            'past' => $d->versions()->with('responsible')->whereIn('state', ['approved', 'rejected'])->when($d->version_id, fn ($q, $id) => $q->whereKeyNot($id))->limit(10)->get()->map(Board::terms(...))->all(),
            'runs' => AiRun::query()->where('deployment_id', $d->id)->latest('created_at')->latest('id')->tap(fn ($q) => $q->limit(20))->get()->map(fn (AiRun $r) => Board::brief($u, $r))->all(),
            'people' => Door::manages($u, $d->company_id) ? Staff::people($d->company_id) : [], 'model' => Judge::modelWhyNot(), 'levels' => Acts::LEVEL_WORDS, 'projects' => self::projects($d), 'needsProject' => self::needsProject()]);
    }

    public function store(Request $r)
    {
        $u = $this->user();
        // من لا يملك إنشاءه يُقال له ذلك (`Staff::create`)، ولا يُسأل من هو
        if (isset(Staff::companies($u)[hub_str($r->input('company'))]) && ($resp = hub_require_stepup())) return $resp;
        $res = Staff::create($u, $r->all());

        return $this->said($res, 'كُتبت شروطه. يبدأ العمل حين يعتمدها غيرُ كاتبها.', isset($res['deployment']) ? route('ai.workforce.show', $res['deployment']->id) : null);
    }

    public function terms(Request $r, string $deployment)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        if (Door::manages($u, $d->company_id) && ($resp = hub_require_stepup())) return $resp;

        $was = $d->versions()->where('state', 'draft')->exists();

        return $this->said(Staff::draft($u, $d, $r->all()), ($was ? 'عُدّلت النسخة التي تنتظر الاعتماد' : 'كُتبت نسخة جديدة تنتظر الاعتماد') . ($d->version_id === null ? '.' : '، والسارية باقية حتى تُعتمد.'));
    }

    public function decide(Request $r, string $deployment, string $version)
    {
        $u = $this->user();
        $d = $this->one($u, $deployment);
        $v = AiDeploymentVersion::query()->where('deployment_id', $d->id)->whereKey($version)->firstOrFail();
        if ($r->input('decision') === 'reject') return $this->said(Staff::reject($u, $d, $v, (string) $r->input('why')), 'رُفضت النسخة.');
        if (Staff::cannotDecide($u, $d, $v) === null && ($resp = hub_require_stepup())) return $resp;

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
        $in = $r->validate(['title' => ['nullable', 'string', 'max:300'], 'what' => ['nullable', 'string', 'max:4000'], 'due' => ['nullable', 'date_format:Y-m-d'], 'task' => ['nullable', 'uuid'],
            'project' => [Rule::requiredIf(! $r->filled('task') && self::needsProject()), 'nullable', Rule::in(array_keys(self::projects($d)))]], ['project.required' => 'اختر المشروع', 'project.in' => 'المشروع خارج ما تراه في هذه الشركة']);
        if (filled($in['task'] ?? null)) return $this->said(Orders::hand($u, $d, (string) $in['task']), 'أُسندت إليه المهمة، ويبدأ خلال دقيقة أو دقيقتين.');
        $res = Orders::give($u, $d, (string) ($in['title'] ?? ''), (string) ($in['what'] ?? ''), $in['due'] ?? null, $in['project'] ?? null);

        return $this->said($res, 'أُسندت إليه المهمة، ويبدأ خلال دقيقة أو دقيقتين.', isset($res['task']) ? route('m.show', ['tasks', $res['task']->id]) : null);
    }

    /** أتطلب المهمّةُ مشروعاً؟ من سجلّ الوحدة لا من هنا */
    private static function needsProject(): bool
    {
        return (bool) (collect((array) (hub_mod('tasks')['fields'] ?? []))->firstWhere('key', 'projectId')['required'] ?? false);
    }

    /** مشاريعُ شركته ممّا يعرضه نموذجُ المهمّة لهذا القارئ @return array<string, string> */
    private static function projects(AiDeployment $d): array
    {
        $mine = Project::query()->where('company_id', $d->company_id)->pluck('id')->flip();

        return array_filter(hub_ref_options_scoped('projects'), fn ($id) => isset($mine[$id]), ARRAY_FILTER_USE_KEY);
    }

    public function hold(Request $r)
    {
        $u = $this->user();
        $scope = is_string($r->input('scope')) ? $r->input('scope') : '';
        $d = $scope === 'deployment' ? $this->one($u, (string) $r->input('deployment')) : null;

        return $this->said(HoldBook::place($u, $scope, (string) $r->input('why'), $r->filled('company') ? (string) $r->input('company') : null, $d), 'أُوقف. لا خطوة بعد الجارية الآن.');
    }

    public function lift(Request $r, string $hold)
    {
        $u = $this->user();

        return $this->said(HoldBook::lift($u, AiHold::query()->findOrFail($hold), (string) $r->input('why')), 'رُفع الإيقاف، ويُكمل ما وقف من مكانه.');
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
        return $this->said(Orders::giveBack($this->person(), $this->run($run), (string) $r->input('why')), 'أُعيدت إليه بسببك، ويكتب غيرها.');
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
