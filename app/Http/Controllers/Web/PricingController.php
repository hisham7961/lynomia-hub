<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Figure;
use App\Support\Money\Money;
use App\Support\Reports\Charts\Points;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** مركز الباقات والتسعير — بطاقاتٌ وهوامشُ ومقارنةُ سوق، وهامشُ أوامر البيع كما بيعت فعلاً */
class PricingController extends Controller
{
    public function index(Request $r)
    {
        abort_unless(hub_can(auth()->user(), 'plans', 'v'), 403);
        $sold = OrderMargins::companyIds($r->user());
        if (SalesScreen::word($r->query(), 'view') !== 'orders') return view('pricing', ['sold' => $sold !== [], 'view' => 'plans']);

        abort_if(($why = OrderMargins::denied($r->user())) !== null, 403, (string) $why);
        abort_if($sold === [], 404);
        $companies = Company::query()->whereIn('id', $sold)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
        [, $company] = CompanyCustomersController::choose($r, $companies);
        $pick = SalesScreen::filters(['company' => $company] + $r->query(), $companies);
        abort_if($pick === null, 404);
        $show = isset(OrderMargins::SHOW[$k = SalesScreen::word($r->query(), 'show')]) ? $k : 'all';
        $a = OrderMargins::read($r->user(), $company, $pick['range'], $show, $page = max(1, $r->integer('page', 1)));
        $lost = $show === OrderMargins::ITEMS ? OrderMargins::losers($r->user(), $company, $a, $page) : null;
        $f = array_diff_key($pick['f'], ['metric' => 1, 'compare' => 1, 'by' => 1]) + ['view' => 'orders'];

        return view('pricing', ['sold' => true, 'view' => 'orders', 'companies' => $companies, 'f' => $f, 'bad' => $pick['bad'], 'show' => $show, 'a' => $a, 'loose' => $lost['loose'] ?? 0, 'unread' => ['before' => $a['state'] === 'ok' && $a['period']['from'] > $pick['range']->from(), 'after' => $a['state'] === 'ok' && $a['period']['to'] < $pick['range']->to()],
            'products' => $goods = OrderMargins::products($r->user(), $company, $a, SalesScreen::word($r->query(), 'cur')), 'points' => $goods === null ? null : Points::of($goods['items']),
            'rows' => (new LengthAwarePaginator($lost['items'] ?? $a['rows'], $lost['count'] ?? $a['count'], 50, $page))->withPath(route('pricing'))->appends($f + ['show' => $show]),
            'fig' => fn (?string $v, string $c) => $v === null ? '—' : (CurrencyCode::iso($c) === null ? "{$v} {$c}" : Figure::of(Money::of($v, $c)))]);
    }
}
