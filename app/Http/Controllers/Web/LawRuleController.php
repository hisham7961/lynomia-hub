<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LawPack;
use App\Models\LawRuleVersion;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Rules\RuleActions;
use App\Support\Law\Rules\RulePage;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Verdicts;
use Illuminate\Http\Request;

/** القواعدُ القانونية لكلِّ دولة: تُكتب وتُوقَّع وتُعتمد، وما تقوله عن كيان. المنطقُ في `App\Support\Law\Rules` */
class LawRuleController extends Controller
{
    public function index(Request $r)
    {
        return view('law.rules.index', RulePage::packs($this->reader($r)));
    }

    public function pack(Request $r, string $id)
    {
        $this->reader($r);

        return view('law.rules.pack', RulePage::pack(LawPack::findOr($id, fn () => abort(404))));
    }

    public function version(Request $r, string $id)
    {
        $u = $this->reader($r);

        return view('law.rules.version', RulePage::version($u, $this->find($id)));
    }

    public function edit(Request $r, string $id)
    {
        abort_unless(RuleScope::writes($this->reader($r)), 403, 'كتابةُ القواعد لمن يكتب الملفَّ القانوني');
        $v = $this->find($id);

        return in_array($v->state, ['draft', 'signed'], true) ? view('law.rules.form', RulePage::form($v)) : redirect()->route('law.rules.version', $v->id);
    }

    public function people(Request $r)
    {
        return view('law.rules.people', RulePage::people($this->reader($r)));
    }

    public function act(Request $r)
    {
        [$page, $id, $said] = RuleActions::run($this->reader($r), hub_str($r->input('do')), $r->all());

        return redirect()->route('law.rules.' . $page, $id === null ? [] : [$id])->with('ok', $said);
    }

    /** ما يُكتب من أجوبةٍ يبقى في هذا الطلب: لا يُحفظ، ولا يُكتب في رابطٍ يُسجَّل */
    public function ask(Request $r, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(RuleScope::isOn(), 404);
        abort_if(($no = EntityScope::denied($u)) !== null, 403, (string) $no);
        $e = EntityScope::find($u, $id);
        abort_unless(RuleScope::judges($u, $e), 403, 'القواعدُ غيرُ مفعَّلةٍ لشركاتك من هذا الكيان');

        return view('law.rules.entity', ['e' => $e, 'name' => EntityScope::name($u, $e), 'of' => Verdicts::of($u, $e, FactShape::day(hub_str($r->input('on'))), array_map(hub_str(...), (array) $r->input('asked', [])))]);
    }

    private function find(string $id): LawRuleVersion
    {
        return LawRuleVersion::with('rule.pack')->findOr($id, fn () => abort(404));
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(RuleScope::isOn(), 404);
        $no = RuleScope::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }
}
