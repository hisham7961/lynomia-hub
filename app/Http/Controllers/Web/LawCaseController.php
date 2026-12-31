<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LegalCase;
use App\Models\User;
use App\Support\Law\LawActions;
use Illuminate\Http\Request;

/** كلفةُ القضية من صفحتها. والقضيةُ نفسُها وحدةُ سجلٍّ (`cases`) تكتبها نماذجُ الوحدات، والمنطقُ في `App\Support\Law\CaseCosts` */
class LawCaseController extends Controller
{
    public function cost(Request $r, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(hub_can($u, 'cases', 'v'), 403, 'لا تملك صلاحية على هذه الوحدة');
        $c = hub_scope(LegalCase::where('id', $id), 'cases', $u)->firstOrFail();

        return redirect()->to(route('m.show', ['cases', $c->id]) . '#cost')->with('ok', LawActions::onCase($u, $c, hub_str($r->input('do')), $r->all()));
    }
}
