<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Connect\Files\ClosedPeriod;
use App\Support\Finance\Closing\ClosingBalances;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** إقفالُ الفترات: يطلبه من يحرّر القيود ويعتمده شخصٌ ثانٍ. الحكمُ كلُّه في `Closings` */
class ClosingController extends Controller
{
    public function index(Request $r)
    {
        abort_if(($why = Closings::denied($r->user())) !== null, 403, (string) $why);
        $companies = Closings::companies($r->user());
        if ($companies === []) return view('closing', ['companies' => [], 'company' => '', 's' => null]);
        [, $company] = CompanyCustomersController::choose($r, $companies);

        return view('closing', ['companies' => $companies, 'company' => $company, 's' => Closings::state($r->user(), $company), 'changed' => ClosedPeriod::changed($r->user(), $company)]);
    }

    /** الأرصدةُ التي أُقفلت عليها، وما تبدّل منها في أودو بعدها */
    public function balances(Request $r, string $id)
    {
        abort_if(($why = Closings::denied($r->user())) !== null, 403, (string) $why);
        $companies = Closings::companies($r->user());
        $company = self::ownerOf($companies, $id);
        $p = $company === null ? null : ClosingBalances::page($r->user(), $company, $id);
        abort_if($p === null, 404);

        return view('closing_balances', ['p' => $p, 'company' => $company, 'name' => $companies[$company]]);
    }

    /** شركةُ هذا الإقفال من شركاته. للويب والجوال @param array<string, string> $companies */
    public static function ownerOf(array $companies, string $id): ?string
    {
        $of = (string) DB::table(PeriodLock::TABLE)->where('id', $id)->value('company_id');

        return isset($companies[$of]) ? $of : null;
    }

    public function act(Request $r)
    {
        abort_if(($why = Closings::denied($r->user())) !== null, 403, (string) $why);
        $in = $r->validate(self::rules(), ['do.*' => 'اختر ما تريد', 'text.max' => 'النصُّ أطولُ من ' . Closings::TEXT_MAX . ' حرف', 'through.*' => 'اختر آخرَ يومٍ في الفترة']);
        $no = Closings::refusal($r->user(), $in['company'], $in['do']);
        abort_if(($no['code'] ?? '') === 'missing', 404);
        abort_if($no !== null, 403, (string) ($no['why'] ?? ''));
        if (Closings::DOES[$in['do']] && ($stop = hub_require_stepup(keepForm: true))) return $stop;
        $res = Closings::act($r->user(), $in['company'], $in['do'], $in);
        abort_if($res['code'] === 'forbidden', 403, (string) $res['why']);
        if (! $res['ok']) return back()->withInput()->with('err', $res['why']);

        return redirect()->route('closing.index', ['company' => $in['company']])->with('ok', ['asked' => 'أُرسل الطلب، وينتظر شخصاً ثانياً', 'closed' => 'أُقفلت الفترة', 'refused' => 'رُفض الطلب', 'withdrawn' => 'سُحب الطلب', 'reopened' => 'أُعيد فتحُ الفترة'][$res['code']]);
    }

    /** للويب والجوال @return array<string, mixed> */
    public static function rules(): array
    {
        return ['company' => ['required', 'string', 'max:36'], 'do' => ['required', 'string', Rule::in(array_keys(Closings::DOES))], 'id' => ['nullable', 'string', 'max:36'],
            'through' => ['nullable', 'date_format:Y-m-d'], 'text' => ['nullable', 'string', 'max:' . Closings::TEXT_MAX]];
    }
}
