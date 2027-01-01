<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Company;
use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Connect\Build\Builder;
use App\Support\Connect\Build\NotBuilt;
use App\Support\Connect\Build\OwnContracts;
use App\Support\Connect\Build\StepForm;
use App\Support\Connect\Build\VersionDesk;
use App\Support\Connect\Build\Writers;
use App\Support\Connect\Build\WrittenManifests;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Shown\DraftPage;
use App\Support\Connect\Shown\VersionPage;
use Closure;
use Illuminate\Http\Request;

/**
 * «كتابة الموصلات»: مسودّةٌ خطوةً خطوة، ثمّ نسخةٌ يعتمدها شخصٌ آخر. المنطقُ في `App\Support\Connect\Build`.
 *
 * الترتيبُ في كلِّ باب: الحقُّ (٤٠٣ ثمّ ٤٠٤)، فتأكيدُ الهويّة حيث يُفتح شيء، فالفعل. والرفضُ والإيقافُ والسحبُ لا تسأل: تُغلق ولا تفتح.
 */
class ConnectBuildController extends Controller
{
    use AsksTheEngine;

    public function __construct(private readonly Builder $builder) {}

    public function index(Request $r, OwnContracts $contracts)
    {
        $user = $this->opens($r);
        $readable = Writers::readers($user);
        $names = $readable === [] ? [] : Company::query()->whereIn('id', $readable)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
        $drafts = $readable === [] ? [] : ConnectProposal::query()->whereIn('company_id', $readable)->where('state', ConnectProposal::OPEN)->orderByDesc('id')->get()->all();
        $versions = [];
        if ($readable !== []) foreach (ConnectManifest::query()->whereIn('company_id', $readable)->orderByDesc('version')->orderByDesc('id')->get() as $one) $versions[$one->key][] = VersionPage::short($one);
        $isWaiting = static fn (array $those): bool => in_array(ConnectManifest::WAITING, array_column($those, 'state'), true);
        uasort($versions, static fn (array $a, array $b): int => [$isWaiting($b), $a[0]['name']] <=> [$isWaiting($a), $b[0]['name']]);

        return view('connect.build.index', [
            'names' => $names, 'keeps' => array_intersect_key($names, array_flip(Writers::companies($user))), 'drafts' => $drafts, 'versions' => $versions, 'isOwner' => hub_is_owner($user), 'feature' => WrittenManifests::FEATURE,
            'contracts' => array_map(static fn (array $one): string => (string) $one['names']['ar'], $contracts->all()),
        ]);
    }

    public function store(Request $r)
    {
        $user = $this->writer($r);
        $company = hub_str($r->input('company'));
        abort_unless(Writers::holds($user, $company), 404);

        return $this->does(fn () => redirect()->route('connectbuild.draft', $this->builder->begin($company, trim(hub_str($r->input('name'))), ['ar' => hub_str($r->input('name_ar')), 'en' => hub_str($r->input('name_en'))], $user, hub_str($r->input('contract')) ?: null)->id)->with('ok', 'بدأت المسودة. لا يُقرأ بها شيء قبل أن يعتمدها شخص آخر.'));
    }

    public function draft(Request $r, string $id)
    {
        $user = $this->opens($r);

        return view('connect.build.draft', ['p' => DraftPage::of(Writers::proposal($user, self::number($id)), $user, hub_str($r->query('step')))]);
    }

    public function step(Request $r, string $id, string $step)
    {
        [$user, $one] = $this->writes($r, $id);

        return $this->does(function () use ($r, $user, $one, $step) {
            $asked = array_values(array_filter((array) $r->input('sets', []), is_string(...)));
            $more = hub_str($r->input('more'));
            $part = StepForm::read($one->told, $step, (array) $r->input('f', []), hub_str($r->input('rest')), array_values(array_unique($more === '' ? $asked : [...$asked, $more])));
            $this->builder->put($one, $step, $part, (int) hub_str($r->input('lock')), $user);

            return redirect()->route('connectbuild.draft', ['id' => $one->id, 'step' => $step])->with('ok', 'حُفظت الخطوة.');
        });
    }

    public function handIn(Request $r, string $id)
    {
        [$user, $one] = $this->writes($r, $id);

        return $this->does(fn () => redirect()->route('connectbuild.version', $this->builder->handIn($one, hub_str($r->input('because')), (int) hub_str($r->input('lock')), $user)->id)->with('ok', 'سُلّمت النسخة. يعتمدها شخص لم يكتب فيها.'));
    }

    public function drop(Request $r, string $id)
    {
        [$user, $one] = $this->writes($r, $id);

        return $this->does(function () use ($user, $one) {
            $this->builder->drop($one, $user);

            return redirect()->route('connectbuild.index')->with('ok', 'تُركت المسودة.');
        });
    }

    public function version(Request $r, string $id)
    {
        $user = $this->opens($r);

        return view('connect.build.version', ['v' => VersionPage::of(Writers::version($user, self::number($id)), $user)]);
    }

    /** الاعتمادُ على ما عُرض بعينه. والرفضُ والسحبُ بسببهما */
    public function decide(Request $r, string $id)
    {
        [$user, $one] = $this->keepsOne($r, $id);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['approve', 'turn_down'], true), 422);
        if ($do === 'approve' && ($stop = hub_require_stepup())) return $stop;

        return $this->does(function () use ($r, $user, $one, $do): string {
            if ($do === 'turn_down') return VersionDesk::turnDown($one, hub_str($r->input('why')), $user)->state === ConnectManifest::WITHDRAWN ? 'سُحبت النسخة.' : 'رُفضت النسخة. يمكن البناء عليها في مسودة جديدة.';
            VersionDesk::approve($one, hub_str($r->input('shown')), $user);

            return 'اعتُمدت النسخة، وصارت هي المعمول بها. الحسابات القائمة تبقى على نسختها.';
        });
    }

    /** ما يُفعل بنسخةٍ اعتُمدت */
    public function act(Request $r, string $id)
    {
        [$user, $one] = $this->keepsOne($r, $id);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['go_on', 'back', 'stop', 'share', 'keep'], true), 422);
        if (in_array($do, ['share', 'keep'], true)) abort_unless(hub_is_owner($user), 403, 'المشاركة مع شركات أخرى لمالك النظام');
        if (in_array($do, ['back', 'share'], true) && ($stop = hub_require_stepup())) return $stop;

        return $this->does(fn () => match ($do) {
            'go_on' => redirect()->route('connectbuild.draft', $this->builder->goOnFrom($one, $user)->id)->with('ok', 'بدأت النسخة التالية كما هذه.'),
            'back' => redirect()->route('connectbuild.version', VersionDesk::goBack($one, $user)->id)->with('ok', 'عادت هذه النسخة إلى العمل.'),
            'stop' => VersionDesk::stop($one, $user) ? 'أُوقفت النسخة. لا يقرأ بها حساب بعد الآن.' : '',
            'share' => VersionDesk::share($one, true, $user) ? 'صارت النسخة لكل الشركات المفعّلة.' : '',
            'keep' => VersionDesk::share($one, false, $user) ? 'عادت النسخة لشركتها وحدها.' : '',
        });
    }

    /** من يرى الشاشة */
    private function opens(Request $r): User
    {
        $user = $this->reader($r);
        $no = Writers::denied($user);

        return $no === null ? $user : abort(403, $no);
    }

    /** من يدير الموصلات في شركةٍ ما */
    private function writer(Request $r): User
    {
        $user = $this->opens($r);
        abort_unless(hub_can($user, Keepers::MODULE, Keepers::KEY), 403, 'كتابة الموصلات لمن يدير حسابات المصادر');

        return $user;
    }

    /** @return array{0: User, 1: ConnectProposal} */
    private function writes(Request $r, string $id): array
    {
        $user = $this->writer($r);

        return [$user, Writers::proposal($user, self::number($id), true)];
    }

    /** @return array{0: User, 1: ConnectManifest} */
    private function keepsOne(Request $r, string $id): array
    {
        $user = $this->writer($r);

        return [$user, Writers::version($user, self::number($id), true)];
    }

    /** يُفعل، وما منع يعود جملتَه ومعه ما كُتب. وما يشبه سرّاً لا يعود إلى حقل @param Closure(): mixed $do */
    private function does(Closure $do): mixed
    {
        try {
            $said = $do();
        } catch (NotBuilt $not) {
            $isAKey = array_filter($not->problems, static fn (string $one): bool => str_starts_with($one, 'key_')) !== [];

            return back()->withInput($isAKey ? [] : request()->except(['secrets', 'example', 'text']))->with('err', $not->getMessage());
        }

        return is_string($said) ? back()->with('ok', $said) : $said;
    }
}
