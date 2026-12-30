<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\User;
use App\Support\Law\Countries;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use Illuminate\Http\Request;

/** الكياناتُ القانونية: القائمةُ والملفُّ والربطُ بالشركات والوصول. المنطقُ في `App\Support\Law`، والحقائقُ في `LawFactController` */
class LawController extends Controller
{
    private const TABS = ['file' => 'الملفّ', 'access' => 'من يصل إليه', 'log' => 'ما كُتب فيه'];

    public function index(Request $r)
    {
        return view('law.index', EntityPage::index($u = $this->reader($r)) + ['hidden' => EntityScope::hidden($u)]);
    }

    public function create(Request $r)
    {
        $u = $this->reader($r);
        abort_unless(EntityScope::mayCreate($u), 403, 'بدءُ ملفِّ كيانٍ لحامل إذن الكتابة فيه');
        $company = hub_str($r->query('company'));
        $for = $company !== '' && EntityScope::onCompany($u, $company, EntityScope::WRITE) ? EntityScope::company($u, $company) : null;

        return view('law.form', $this->lists($u) + ['e' => null, 'for' => $for, 'forName' => $for === null ? null : EntityPage::companyNames($u, collect([(string) $for->id]))[(string) $for->id] ?? null, 'now' => $for === null ? [] : EntityDesk::fromCompany($u, $for)]);
    }

    public function store(Request $r)
    {
        $u = $this->reader($r);
        $company = hub_str($r->input('company'));
        $for = $company === '' ? null : (EntityScope::onCompany($u, $company, EntityScope::WRITE) ? EntityScope::company($u, $company) : abort(404));
        $e = EntityDesk::create($u, $r->only($this->fields()), $for);

        return redirect()->route('law.entity', $e->id)->with('ok', $for === null ? 'بدأ الملفّ. اكتب من يملك الكيان، ثم اربطه بشركته.' : 'بدأ الملفّ، واقتُرح ربطُه بالشركة. يفتحه لأهلها من يتحقّق من الربط.');
    }

    public function entity(Request $r, string $id)
    {
        [$u, $e] = $this->open($r, $id);
        $grants = EntityScope::mayGrant($u, $e);
        $tabs = $grants ? self::TABS : array_diff_key(self::TABS, ['access' => 1]);
        $tab = isset($tabs[$t = hub_str($r->query('tab'))]) ? $t : 'file';
        $day = FactShape::isDay($d = hub_str($r->query('on'))) && $d < today()->toDateString() ? $d : today()->toDateString();

        return view('law.entity', ['e' => $e, 'tabs' => $tabs, 'tab' => $tab, 'name' => EntityScope::name($u, $e), 'mayWrite' => EntityScope::mayWrite($u, $e)] + match ($tab) {
            'file' => EntityPage::file($u, $e, $day) + ['waiting' => EntityPage::waiting($u, $e), 'linkable' => $this->linkable($u, $e)],
            'access' => ['grants' => ($g = $e->grants()->with('user')->orderByDesc('created_at')->orderByDesc('id')->get()), 'who' => EntityPage::people([...$g->pluck('granted_by'), ...$g->pluck('revoked_by')]), 'through' => GrantDesk::throughCompanies($e),
                'receivers' => GrantDesk::receivers($u, $e), 'mayPrivate' => EntityScope::seesPrivate($u, $e)],
            'log' => ['log' => EntityPage::log($u, $e, EntityScope::seesPrivate($u, $e))],
        });
    }

    public function edit(Request $r, string $id)
    {
        [$u, $e] = $this->open($r, $id);
        abort_unless(EntityScope::mayWrite($u, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');

        return view('law.form', $this->lists($u) + ['e' => $e, 'name' => EntityScope::name($u, $e), 'for' => null, 'forName' => null, 'now' => array_diff_key(EntityDesk::said($e), array_flip(EntityScope::hidden($u))) + ['notes' => $e->notes]]);
    }

    public function act(Request $r, string $id)
    {
        [$u, $e] = $this->open($r, $id);
        $s = fn (string $f) => hub_str($r->input($f));
        $do = $s('do');
        if ($stop = $this->confirms($u, $e, $do, $s('link'), $s('company'))) return $stop;
        [$tab, $said] = match ($do) {
            'save' => ['file', $this->tell('حُفظ', fn () => EntityDesk::update($u, $e, $r->only($this->fields()), $s('how') === 'change' ? $s('from') : null, $s('reason')))],
            'propose' => ['file', $this->tell('اقتُرح الربط. لا يفتح الملفَّ لأحدٍ حتى يتحقّق منه غيرُك.', fn () => LinkDesk::propose($u, $e, $s('company'), $s('basis')))],
            'verify' => ['file', $this->tell('تُحقِّق من الربط، وفُتح الملفُّ لمن يقرأ ملفَّ هذه الشركة', fn () => LinkDesk::verify($u, $e, $s('link'), $s('seen')))],
            'unlink' => ['file', $this->tell('انتهى الربط، وبقي سببُه في السجل', fn () => LinkDesk::end($u, $e, $s('link'), $s('reason')))],
            'give' => ['access', $this->tell('مُنح الوصول', fn () => GrantDesk::give($u, $e, ['user' => $s('user'), 'purpose' => $s('purpose'), 'from' => $s('from'), 'until' => $s('until'), 'areas' => array_values(array_filter(array_map(hub_str(...), (array) $r->input('areas', []))))]))],
            'take' => ['access', $this->took(GrantDesk::takeBack($u, $e, $s('grant'), $s('reason')))],
            'discard' => ['gone', $this->tell('حُذفت المسودة', fn () => EntityDesk::discard($u, $e))],
            default => abort(422),
        };
        // من أنهى الربطَ الذي كان يفتح له الملفَّ لا يصله بعده
        if ($tab === 'gone' || ! EntityScope::reaches($u, $id)) return redirect()->route('law.index')->with('ok', $said);

        return redirect()->route('law.entity', [$id] + ($tab === 'file' ? [] : ['tab' => $tab]))->with('ok', $said);
    }

    /**
     * ما يفتح الملفَّ لغيره أو يغلقه عنه يسبقه تأكيدُ الهوية: بعد الحقّ، وقبل الكتابة. ومن سيُردّ لا يُطلب منه رمز، وردُّ اقتراحٍ لا يسأل.
     *
     * @return \Symfony\Component\HttpFoundation\Response|null
     */
    private function confirms(User $u, LegalEntity $e, string $do, string $link, string $company)
    {
        if (in_array($do, ['give', 'take'], true)) {
            abort_unless(EntityScope::mayGrant($u, $e), 403, 'منحُ الوصول وسحبُه لحامل إذنه');

            return hub_require_stepup(route('law.entity', [$e->id, 'tab' => 'access'], false));
        }
        if (! in_array($do, ['propose', 'verify', 'unlink'], true)) return null;
        abort_unless(EntityScope::mayWrite($u, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        $l = $do === 'propose' ? null : $e->links()->whereKey($link)->firstOrFail();
        $refused = match ($do) {
            'propose' => ! EntityScope::onCompany($u, $company, EntityScope::WRITE),
            'verify' => LinkDesk::unverifiable($u, $l) !== null,
            default => $l->state !== 'verified',
        };

        return $refused ? null : hub_require_stepup(route('law.entity', $e->id, false));
    }

    /** @param list<string> $left */
    private function took(array $left): string
    {
        return 'سُحب الوصول.' . ($left === [] ? '' : ' وما أعطاه هو باقٍ، فراجعه: ' . implode('، ', $left) . '.');
    }

    /** @return array<string, string> شركاتٌ يكتب ملفَّها ولا كيانَ لها بعد */
    private function linkable(User $u, LegalEntity $e): array
    {
        if ($e->status === 'dissolved' || ! EntityScope::mayWrite($u, $e) || ! hub_can($u, 'companies', EntityScope::WRITE)) return [];
        $mine = EntityScope::companyIds($u);

        return EntityPage::companyNames($u, collect(array_diff($mine, LegalEntityCompany::whereIn('live_key', $mine)->orderBy('id')->pluck('live_key')->all())));
    }

    /** @return array<string, mixed> */
    private function lists(User $u): array
    {
        return ['countries' => Countries::NAMES, 'forms' => array_values(array_diff((array) (collect(hub_mod('companies')['fields'] ?? [])->firstWhere('key', 'type')['options'] ?? []), ['أخرى'])), 'hidden' => EntityScope::hidden($u)];
    }

    /** @return list<string> */
    private function fields(): array
    {
        return [...array_keys(EntityDesk::SAYS), 'notes', 'another'];
    }

    private function tell(string $said, callable $do): string
    {
        $do();

        return $said;
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(EntityScope::isOn(), 404);
        $no = EntityScope::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }

    /** @return array{0: User, 1: LegalEntity} */
    private function open(Request $r, string $id): array
    {
        $u = $this->reader($r);

        return [$u, EntityScope::find($u, $id)];
    }
}
