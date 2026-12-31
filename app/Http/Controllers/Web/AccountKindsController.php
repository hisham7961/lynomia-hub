<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Insights\Books\Kinds\AccountSorting;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Kinds\KindList;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Figure;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;

/** نوعُ كلِّ حساب إيرادٍ ومصروف: ما قيل فيه، وما يُقترح ودليلُه، ومن يقوله. الحسابُ في `Insights\Books\Kinds` */
class AccountKindsController extends Controller
{
    public function index(Request $r)
    {
        $companies = $this->companies($r);
        if ($companies === []) return view('companybooks.kinds', ['companies' => [], 'pick' => '']);
        $asked = SalesScreen::word($r->query(), 'company');
        abort_if($asked !== '' && ! isset($companies[$asked]), 404);
        $was = session('hub.company');
        $pick = $asked !== '' ? $asked : (is_string($was) && isset($companies[$was]) ? $was : (string) array_key_first($companies));
        $side = SalesScreen::word($r->query(), 'side') === 'income' ? 'income' : 'expense';
        $b = Books::for($r->user(), $pick);

        return view('companybooks.kinds', ['companies' => $companies, 'pick' => $pick, 'side' => $side, 'a' => AccountSorting::accounts($r->user(), $b, $side), 'names' => KindList::names($side), 'means' => KindList::meanings($side),
            'may' => AccountSorting::maySort($r->user()), 'cur' => $b->stop === null ? CurrencyCode::label($b->currency) : '',
            'fig' => fn (string $v) => CurrencyCode::iso($b->currency) === null ? '—' : Figure::of(Money::of($v, $b->currency))]);
    }

    public function give(Request $r)
    {
        $this->companies($r);
        $in = $r->validate(self::RULES, ['kind.*' => 'اختر نوعاً من القائمة', 'note.*' => 'الملاحظةُ أطولُ من ' . AccountSorting::NOTE_MAX . ' حرف']);
        $res = AccountSorting::give($r->user(), $in['company'], $in['account'], $in['kind'] ?? null, $in['note'] ?? null, $in['seen'] ?? null);
        abort_if($res['code'] === 'missing', 404);
        abort_if($res['code'] === 'forbidden', 403, (string) $res['why']);

        return $res['ok'] ? back()->with('ok', blank($in['kind'] ?? null) ? 'عاد الحسابُ غيرَ مصنَّف' : 'حُفظ التصنيف') : back()->with('err', $res['why']);
    }

    /** للويب والجوال */
    public const RULES = ['company' => ['required', 'string', 'max:36'], 'account' => ['required', 'string', 'max:64'], 'kind' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:' . AccountSorting::NOTE_MAX], 'seen' => ['nullable', 'string', 'max:40']];

    /** @return array<string, string> */
    private function companies(Request $r): array
    {
        $why = MirrorScope::deniedArea(Books::AREA, $r->user());
        abort_if($why !== null, 403, (string) $why);

        return AccountSorting::companies($r->user());
    }
}
