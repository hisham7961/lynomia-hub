<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Marketing\MarketDesk;
use App\Support\Marketing\MarketScope;
use App\Support\Marketing\MarketScreen;
use Illuminate\Http\Request;

/** الحملاتُ والتجارب. البابُ `MarketScope`، والكتابةُ كلُّها في `MarketDesk` */
class MarketingController extends Controller
{
    public function index(Request $r)
    {
        $this->door($r);
        $companies = MarketScope::companies($r->user());
        if ($companies === []) return view('marketing.index', ['companies' => [], 'company' => '', 's' => null, 'names' => []]);
        [, $company] = CompanyCustomersController::choose($r, $companies);

        return view('marketing.index', ['companies' => $companies, 'company' => $company, 's' => MarketScreen::company($r->user(), $company, max(1, (int) hub_str($r->query('page')))), 'names' => MarketScreen::names($company)]);
    }

    public function campaign(Request $r, string $id)
    {
        $this->door($r);

        return view('marketing.campaign', ['s' => MarketScreen::campaign($r->user(), MarketScope::campaign($r->user(), $id) ?? abort(404), trim(hub_str($r->query('no')))), 'no' => trim(hub_str($r->query('no')))]);
    }

    public function experiment(Request $r, string $id)
    {
        $this->door($r);
        $e = MarketScope::experiment($r->user(), $id) ?? abort(404);

        $x = MarketScreen::experiment($r->user(), $e);

        return view('marketing.experiment', ['e' => $x, 'names' => MarketScreen::names((string) $e->company_id, $x['campaign'])]);
    }

    public function act(Request $r)
    {
        $this->door($r);
        abort_unless(MarketScope::mayWrite($r->user()), 403, 'يكتب في التسويق من يعدّل المنشوراتِ وما صُرف عليها');
        $done = MarketDesk::act($r->user(), $r->validate(MarketDesk::rules()));

        return ($done['experiment'] === null ? redirect()->route('marketing.campaign', $done['campaign']) : redirect()->route('marketing.experiment', $done['experiment']))->with('ok', $done['say']);
    }

    private function door(Request $r): void
    {
        abort_if(($why = MarketScope::denied($r->user())) !== null, 403, (string) $why);
    }
}
