<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Law\EntityForm;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\LawActions;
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
        return view('law.form', EntityForm::fresh($this->reader($r), hub_str($r->query('company'))));
    }

    public function store(Request $r)
    {
        [$e, $said] = LawActions::start($this->reader($r), $r->all());

        return redirect()->route('law.entity', $e->id)->with('ok', $said);
    }

    public function entity(Request $r, string $id)
    {
        [$u, $e] = $this->open($r, $id);
        $grants = EntityScope::mayGrant($u, $e);
        $tabs = $grants ? self::TABS : array_diff_key(self::TABS, ['access' => 1]);
        $tab = isset($tabs[$t = hub_str($r->query('tab'))]) ? $t : 'file';

        return view('law.entity', ['e' => $e, 'tabs' => $tabs, 'tab' => $tab, 'name' => EntityScope::name($u, $e), 'mayWrite' => EntityScope::mayWrite($u, $e)] + match ($tab) {
            'file' => EntityPage::file($u, $e, FactShape::day(hub_str($r->query('on')))) + ['waiting' => EntityPage::waiting($u, $e), 'linkable' => EntityPage::linkable($u, $e)],
            'access' => EntityPage::access($u, $e),
            'log' => ['log' => EntityPage::log($u, $e, EntityScope::seesPrivate($u, $e))],
        });
    }

    public function edit(Request $r, string $id)
    {
        return view('law.form', EntityForm::of(...$this->open($r, $id)));
    }

    public function act(Request $r, string $id)
    {
        [$u, $e] = $this->open($r, $id);
        $do = hub_str($r->input('do'));
        $back = [$id] + (in_array($do, ['give', 'take'], true) ? ['tab' => 'access'] : []);
        if (LawActions::entityAsksWho($u, $e, $do, $r->all()) && ($stop = hub_require_stepup(route('law.entity', $back, false)))) return $stop;
        $said = LawActions::onEntity($u, $e, $do, $r->all());

        // المسودةُ ذهبت، أو أُنهي الربطُ الذي كان يفتح له الملفَّ فلا يصله بعده
        return (EntityScope::reaches($u, $id) ? redirect()->route('law.entity', $back) : redirect()->route('law.index'))->with('ok', $said);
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
