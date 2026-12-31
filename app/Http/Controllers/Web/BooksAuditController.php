<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Figure;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** تدقيقُ الدفاتر: ما وُجد وما فُحص، والملاحظةُ بمستندها، وقرارُ الإنسان فيها. الحسابُ في `Insights\Books\Audit` */
class BooksAuditController extends Controller
{
    public function index(Request $r)
    {
        $companies = $this->companies($r);
        $asked = SalesScreen::word($r->query(), 'company');
        abort_if($asked !== '' && ! isset($companies[$asked]), 404);
        $was = session('hub.company');
        $pick = $asked !== '' ? $asked : (is_string($was) && isset($companies[$was]) ? $was : (string) array_key_first($companies));
        if ($companies === []) return view('companybooks.audit', ['companies' => [], 'pick' => '']);

        $state = isset(BooksFindings::STATES[$s = SalesScreen::word($r->query(), 'state')]) ? $s : 'waiting';
        $check = AuditCatalogue::known($c = SalesScreen::word($r->query(), 'check')) ? $c : null;
        $b = Books::for($r->user(), $pick);

        return view('companybooks.audit', ['companies' => $companies, 'pick' => $pick, 'state' => $state, 'check' => $check, 'counts' => BooksFindings::counts($b), 'checks' => BooksFindings::checks($b), 'hidden' => BooksFindings::hidden($b), 'names' => $b->names,
            'rows' => BooksFindings::page($b, $r->user(), $state, $check, max(1, min(100_000, $r->integer('page', 1))))->withPath($r->url())->appends($r->except('page')), 'fig' => self::figure()]);
    }

    public function show(Request $r, string $id)
    {
        $this->companies($r);
        $one = BooksFindings::one($r->user(), $id);
        abort_if($one === null, 404);
        $f = $one['finding'];
        $may = $one['why'] === null;

        return view('companybooks.finding', $one + ['f' => $f, 'may' => $may, 'opens' => $may && FindingDecision::mayOpenTask($r->user()) && ! ($f['task']['open'] ?? false), 'people' => $may && FindingDecision::mayOpenTask($r->user()) ? SalesFollowUp::assignable($one['books']->companyId) : [],
            'company' => $one['books']->companyId, 'cur' => CurrencyCode::label($one['books']->currency), 'fig' => self::figure(), 'draft' => mb_substr(FindingDecision::title((object) ['check_key' => $f['check'], 'reference' => $f['reference']]), 0, 200)]);
    }

    public function decide(Request $r, string $id)
    {
        $this->companies($r);
        $in = $r->validate(self::rules(), self::messages());
        $res = FindingDecision::decide($r->user(), $id, $in);
        abort_if($res['code'] === 'missing', 404);
        if (! $res['ok']) return $res['code'] === 'reason' ? back()->withInput()->withErrors(['reason' => $res['why']]) : back()->withInput()->with('err', $res['why']);

        return redirect()->route('companybooks.finding', $id)->with('ok', $in['decision'] === FindingDecision::AGAIN ? 'أُعيدت الملاحظةُ إلى الانتظار' : 'حُفظ القرار: ' . FindingDecision::WHAT[$in['decision']][0]);
    }

    /** قواعدُ القرار للويب والجوال @return array<string, mixed> */
    public static function rules(): array
    {
        return ['decision' => ['required', Rule::in([...array_keys(FindingDecision::WHAT), FindingDecision::AGAIN])], 'seen' => ['required', 'string', 'max:64'], 'reason' => ['nullable', 'string', 'max:' . FindingDecision::REASON_MAX],
            'title' => ['nullable', 'string', 'max:200'], 'assignee_id' => ['nullable', 'string', 'max:36'], 'due' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today']];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['decision.*' => 'اختر قراراً', 'reason.max' => 'السببُ أطولُ من ' . FindingDecision::REASON_MAX . ' حرف', 'due.*' => 'اختر موعداً من اليوم فصاعداً'];
    }

    /** @return array<string, string> */
    private function companies(Request $r): array
    {
        $why = MirrorScope::deniedArea(Books::AREA, $r->user());
        abort_if($why !== null, 403, (string) $why);

        return BooksFindings::companies($r->user());
    }

    private static function figure(): \Closure
    {
        return fn (?string $v, ?string $cur) => $v === null || CurrencyCode::iso($cur) === null ? new \Illuminate\Support\HtmlString('—') : Figure::of(Money::of($v, (string) $cur));
    }
}
