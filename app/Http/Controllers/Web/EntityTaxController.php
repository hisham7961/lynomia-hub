<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Law\Tax\TaxDesk;
use App\Support\Law\Tax\TaxPage;
use Illuminate\Http\Request;

/** ضرائبُ الكيانات كما كُتبت، وبجانبها الدفاتر. لا تُحسب هنا ضريبةٌ ولا تُذكر نسبة */
class EntityTaxController extends Controller
{
    public function index(Request $r)
    {
        $u = $this->reader($r);
        $all = TaxDesk::entities($u);
        $id = hub_str($r->query('entity'));
        abort_if($id !== '' && ! isset($all[$id]), 404);
        $id = $id !== '' ? $id : (string) array_key_first($all);

        return view('entitytaxes.index', ['entities' => $all, 'page' => $id === '' ? null : TaxPage::of($u, TaxDesk::entity($u, $id), hub_str($r->query('month')))]);
    }

    public function act(Request $r, string $id)
    {
        $u = $this->reader($r);
        $e = TaxDesk::entity($u, $id);
        abort_unless(TaxDesk::mayWrite($u, $e), 403, 'يكتبها من يكتب ملفَّ هذا الكيان');
        $tax = hub_str($r->input('tax'));
        $accounts = fn () => array_map('strval', array_keys(TaxPage::accounts($u, $e)));
        match (hub_str($r->input('do'))) {
            'open' => TaxDesk::open($u, $e, $r->all(), $accounts()),
            'accounts' => TaxDesk::accounts($u, $e, $tax, $r->all(), $accounts()),
            'record' => TaxDesk::record($u, $e, $tax, $r->all(), TaxPage::reached($u, $e)),
            'withdraw' => TaxDesk::withdraw($u, $e, $tax, hub_str($r->input('record')), $r->input('reason')),
            'close', 'reopen' => TaxDesk::close($u, $e, $tax, $r->input('do') === 'close'),
            default => abort(404),
        };

        return redirect()->route('entitytaxes.index', ['entity' => $e->id])->with('ok', 'حُفظ');
    }

    private function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(TaxDesk::areReady(), 404);
        $no = TaxDesk::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }
}
