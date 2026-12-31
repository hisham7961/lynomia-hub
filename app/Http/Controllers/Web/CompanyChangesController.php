<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeFollowUp;
use App\Support\Insights\Changes\ChangeScreen;
use App\Support\Insights\Changes\PaymentLimit;
use App\Support\Insights\Changes\SupplierPrice;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Figure;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ما تغيّر ولم ينتبه له أحد: الملاحظاتُ بأرقامها وفترتها ومصدرها، وخلف كلٍّ منها سجلُّها. الحسابُ في `Insights\Changes` */
class CompanyChangesController extends Controller
{
    public function index(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        $u = $r->user();
        if ($company === '') return view('companychanges.index', ['companies' => [], 'company' => '', 's' => null]);
        $s = ChangeScreen::read($u, $company);
        $follows = [];
        foreach (array_keys($s['groups']) as $g) $follows[$g] = ChangeFollowUp::for($g)->state($u, $company);

        return view('companychanges.index', ['companies' => $companies, 'company' => $company, 's' => $s, 'follows' => $follows, 'fig' => self::figure(), 'limit' => self::limitOf($u, $company, $s)]);
    }

    public function show(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        $what = SalesScreen::word($r->query(), 'what');
        abort_unless($company !== '' && ChangeCatalogue::known($what), 404);
        $one = ChangeScreen::one($r->user(), $company, $what, SalesScreen::word($r->query(), 'of'));
        abort_if($one === null, 404);
        $behind = $one['change'] === null ? null : SupplierPrice::behind($r->user(), $company, $one['change'], max(1, min(100_000, $r->integer('page', 1))))?->withPath($r->url())->appends($r->except('page'));

        $next = ChangeFollowUp::for($group = ChangeCatalogue::group($what))->state($r->user(), $company);

        return view('companychanges.show', $one + ['company' => $company, 'companyName' => $companies[$company], 'behind' => $behind, 'fig' => self::figure(), 'next' => $next, 'group' => $group,
            'groupLabel' => ChangeCatalogue::GROUPS[$group]['label'], 'people' => $next['can_decide'] ? SalesFollowUp::assignable($company) : []]);
    }

    public function limit(Request $r)
    {
        abort_unless(PaymentLimit::maySet($r->user()), 403, 'حدُّ الدفعة الكبيرة يكتبه المالك');
        $d = $r->validate(['company' => ['required', 'string'], 'limit' => ['nullable', 'string', 'max:24']], ['limit.*' => 'اكتب المبلغَ رقماً']);
        abort_unless(isset(ChangeScreen::companies($r->user(), $d['company'])[$d['company']]), 404);
        PaymentLimit::set($r->user(), $d['company'], $d['limit'] ?? null);

        return redirect()->route('companychanges.index', ['company' => $d['company']])->with('ok', blank($d['limit'] ?? null) ? 'رُفع الحدّ، ولم تعد الدفعاتُ يُنظر فيها' : 'حُفظ الحدّ');
    }

    public function followUp(Request $r)
    {
        $d = $this->decided($r, CompanyCustomersController::RULES);

        return CompanyCustomersController::opened(ChangeFollowUp::for($d['what'])->open($r->user(), $d['company'], $d));
    }

    public function rejectFollowUp(Request $r)
    {
        $d = $this->decided($r, CompanyCustomersController::REJECT, ['reason.required' => 'اكتب سببَ الرفض']);

        return CompanyCustomersController::rejected(ChangeFollowUp::for($d['what'])->reject($r->user(), $d['company'], $d['reason']));
    }

    /** قرارٌ في مجموعةٍ يقرؤها، للويب والجوال @param array<string, mixed> $rules @param array<string, string> $say @return array<string, mixed> */
    public static function decided(Request $r, array $rules, array $say = []): array
    {
        $d = $r->validate($rules + ['what' => ['required', Rule::in(array_keys(ChangeCatalogue::GROUPS))]], $say + ['what.*' => 'مجموعةٌ غيرُ معروفة']);
        abort_unless(isset(ChangeScreen::companies($r->user(), $d['company'])[$d['company']])
            && array_intersect(ChangeCatalogue::of($d['what']), ChangeCatalogue::readable($r->user(), $d['company'])) !== [], 404);

        return $d;
    }

    /** الحدُّ لمن يقرأ الدفاتر، ومن يكتبه @param array<string, mixed> $s @return array{may: bool, amount: ?string, currency: ?string}|null */
    private static function limitOf(User $u, string $company, array $s): ?array
    {
        if (! isset($s['groups']['books'])) return null;

        return ['may' => PaymentLimit::maySet($u)] + (PaymentLimit::told($company) ?? ['amount' => null, 'currency' => null]);
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function pick(Request $r): array
    {
        abort_if(($why = MirrorScope::denied($r->user())) !== null, 403, (string) $why);

        return CompanyCustomersController::choose($r, ChangeScreen::companies($r->user()));
    }

    private static function figure(): \Closure
    {
        return fn (?string $v, ?string $cur) => $v === null || CurrencyCode::iso($cur) === null ? new \Illuminate\Support\HtmlString('—') : Figure::of(Money::of($v, (string) $cur));
    }
}
