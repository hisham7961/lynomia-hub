<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LawRuleVersion;
use App\Models\User;
use App\Support\Law\Countries;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Simulation;
use Illuminate\Http\Request;

/** أثرُ مسودةِ قاعدةٍ قبل اعتمادها، وما يُعرف قبل دخول دولة. قراءةٌ لا تحفظ شيئاً: `App\Support\Law\Rules\Simulation` */
class LawSimulationController extends Controller
{
    public function compare(Request $r, string $id)
    {
        $u = $this->reader($r);
        $v = LawRuleVersion::with('rule.pack')->findOr($id, fn () => abort(404));

        return view('law.rules.compare', ['v' => $v, 'country' => Countries::name($v->rule?->pack?->country), 'of' => Simulation::of($u, $v)]);
    }

    public function entering(Request $r)
    {
        $this->reader($r);
        $c = hub_str($r->query('country'));
        abort_if($c !== '' && Countries::name($c) === null, 404);

        return view('law.rules.entering', ['country' => $c, 'name' => Countries::name($c), 'of' => $c === '' ? null : Simulation::entering($c)]);
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(RuleScope::isOn(), 404);
        abort_if(($no = RuleScope::denied($u)) !== null, 403, (string) $no);
        abort_unless(Simulation::reads($u), 403, 'أثرُ تغيير القاعدة غيرُ مفعَّلٍ لشركاتك');

        return $u;
    }
}
