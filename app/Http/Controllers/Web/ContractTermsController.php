<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Support\Law\Terms\TermDesk;
use App\Support\Law\Terms\TermScope;
use App\Support\Law\Terms\TermScreen;
use Illuminate\Http\Request;

/** بنودُ العقود وما وقع منها. البابُ `TermScope`، والكتابةُ كلُّها في `TermDesk` */
class ContractTermsController extends Controller
{
    public function index(Request $r)
    {
        abort_if(($why = TermScope::denied($r->user())) !== null, 403, (string) $why);
        $companies = TermScope::companies($r->user());
        if ($companies === []) return view('terms.index', ['companies' => [], 'company' => '', 's' => null]);
        [, $company] = CompanyCustomersController::choose($r, $companies);

        return view('terms.index', ['companies' => $companies, 'company' => $company, 's' => TermScreen::contracts($r->user(), $company, max(1, (int) hub_str($r->query('page'))))]);
    }

    public function show(Request $r, string $id)
    {
        return view('terms.show', ['s' => TermScreen::contract($r->user(), $this->find($r, $id))]);
    }

    public function act(Request $r, string $id)
    {
        $c = $this->find($r, $id);
        abort_unless(TermScope::mayWrite($r->user(), (string) $c->company_id), 403, 'بنودُ العقد يكتبها من يعدّل العقدَ ومبلغَه');
        $in = $r->validate(TermDesk::rules());

        return redirect()->route('terms.show', $c->id)->with('ok', TermDesk::act($r->user(), $c, $in['do'], $in));
    }

    private function find(Request $r, string $id): Contract
    {
        abort_if(($why = TermScope::denied($r->user())) !== null, 403, (string) $why);

        return TermScope::contract($r->user(), $id) ?? abort(404);
    }
}
