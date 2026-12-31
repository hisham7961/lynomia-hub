<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\GovernanceAct;
use App\Models\User;
use App\Support\Law\LawActions;
use Illuminate\Http\Request;

/** ما يُفعل بالمحضر من صفحته: يُطلب اعتمادُه أو إلغاؤه ويُحسم، وتُكتب دفعاتُ أرباحه. والمحضرُ نفسُه وحدةُ سجلٍّ (`acts`)، والمنطقُ في `App\Support\Law` */
class LawActController extends Controller
{
    public function act(Request $r, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(hub_can($u, 'acts', 'v'), 403, 'لا تملك صلاحية على هذه الوحدة');
        $a = hub_scope(GovernanceAct::where('id', $id), 'acts', $u)->firstOrFail();
        $do = hub_str($r->input('do'));
        if (LawActions::actAsksWho($u, $a, $do) && ($stop = hub_require_stepup(route('m.show', ['acts', $a->id], false)))) return $stop;
        $said = LawActions::onAct($u, $a, $do, $r->all());

        return redirect()->to(route('m.show', ['acts', $a->id]) . (in_array($do, ['pay', 'unpay'], true) ? '#dividend' : '#state'))->with('ok', $said);
    }
}
