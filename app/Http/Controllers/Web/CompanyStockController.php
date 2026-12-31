<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Insights\Commerce\StockFollowUp;
use App\Support\Insights\Commerce\StockScreen;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Commerce\StockMinimums;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;

/** ماذا سينفد ومتى: كلُّ صنفٍ بمتاحه وبيعه وما هو قادم، وسجلاتُه خلفه. الحارسُ `MirrorScope` بمجال المخزون */
class CompanyStockController extends Controller
{
    public function index(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        $u = $r->user();
        $s = $company === '' ? null : StockScreen::read($u, $company, SalesScreen::word($r->query(), 'state'), max(1, $r->integer('page', 1)));
        $s === null ?: $s['rows']->withPath(route('companystock.index'))->appends(['company' => $company, 'state' => $s['filter']]);
        $next = $company === '' ? null : (new StockFollowUp())->state($u, $company);

        return view('companystock.index', ['companies' => $companies, 'company' => $company, 's' => $s, 'next' => $next, 'people' => $next['can_decide'] ?? false ? SalesFollowUp::assignable($company) : []]);
    }

    public function item(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        $i = $company === '' ? null : StockScreen::item($r->user(), $company, SalesScreen::word($r->query(), 'item'));
        abort_if($i === null, 404);

        return view('companystock.item', ['i' => $i, 'canMinimum' => hub_can($r->user(), 'stock', 'e') && StockMinimums::ready(), 'company' => $company, 'companyName' => $companies[$company]]);
    }

    /** حدٌّ أدنى لصنفٍ يراه، بيدِ من يعدّل المخزون. والفارغُ يمحوه */
    public function minimum(Request $r)
    {
        [, $company] = $this->pick($r);
        abort_unless(hub_can($r->user(), 'stock', 'e') && StockMinimums::ready(), 403);
        $i = $company === '' ? null : StockScreen::item($r->user(), $company, SalesScreen::word($r->all(), 'item'));
        abort_if($i === null, 404);
        $d = $r->validate(['minimum' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,4})?$/']], ['minimum.regex' => 'اكتب كميّةً بالأرقام، مثل 20 أو 2.5']);
        StockMinimums::put($r->user(), $company, $i['key'], $i['name'], $d['minimum'] ?? null);

        return redirect()->route('companystock.item', ['company' => $company, 'item' => $i['key']])->with('ok', ($d['minimum'] ?? null) === null ? 'مُحي الحدُّ الأدنى.' : 'حُفظ الحدُّ الأدنى.');
    }

    public function followUp(Request $r)
    {
        $d = $r->validate(CompanyCustomersController::RULES);
        abort_unless(isset(StockScreen::companies($r->user())[$d['company']]), 404);

        return CompanyCustomersController::opened((new StockFollowUp())->open($r->user(), $d['company'], $d));
    }

    public function rejectFollowUp(Request $r)
    {
        $d = $r->validate(CompanyCustomersController::REJECT, ['reason.required' => 'اكتب سببَ الرفض']);
        abort_unless(isset(StockScreen::companies($r->user())[$d['company']]), 404);

        return CompanyCustomersController::rejected((new StockFollowUp())->reject($r->user(), $d['company'], $d['reason']));
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function pick(Request $r): array
    {
        abort_if(($why = MirrorScope::deniedArea('stock', $r->user())) !== null, 403, (string) $why);

        return CompanyCustomersController::choose($r, StockScreen::companies($r->user()));
    }
}
