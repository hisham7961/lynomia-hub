<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\User;
use App\Support\Insights\Planning\BudgetFollowUp;
use App\Support\Insights\Planning\CashFollowUp;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\CashFloor;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Planning\Track;
use App\Support\Metrics\Planning\Trials;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** «إلى أين نتجه»: هل نصل، ومتى يضيق النقد، وماذا أفعل. الحسابُ في `Metrics\Planning`، وهنا الاختيارُ والكتابةُ بقرار إنسان */
class CompanyOutlookController extends Controller
{
    private const LEVERS = ['sales', 'price', 'delay', 'expense', 'once'];

    public function index(Request $r)
    {
        [$companies, $company] = $this->pick($r);
        $u = $r->user();
        $o = $company === '' ? null : Outlook::read($u, $company, $r->query());
        abort_if($company !== '' && $o === null, 404);
        $follow = [];
        if ($o !== null) {
            // الراصدُ يقترح للمصروف، والمهمّةُ تُعرض حيث تُقرأ أرقامُها
            if ($o['forecast_on']) $follow['cash'] = (new CashFollowUp([$company => $o['cash']]))->state($u, $company);
            if ($o['budgets_on'] && $o['basis'] === Basis::EXPENSE) $follow['budget'] = (new BudgetFollowUp())->state($u, $company);
            // ما يُعرض منها وحدَه، والمقصودةُ من رابطها أوّلاً: إليها يشير `#followup`
            $follow = array_filter($follow, fn (array $f) => $f['task'] !== null || $f['draft'] !== null || $f['taken']);
            if ($r->query('part') === 'budget') $follow = array_reverse($follow);
        }

        return view('companyoutlook.index', ['companies' => $companies, 'company' => $company, 'o' => $o, 'follow' => $follow,
            'people' => array_filter(array_column($follow, 'can_decide')) === [] ? [] : SalesFollowUp::assignable($company),
            'keep' => ['company' => $company, 'basis' => $o['basis'] ?? ''], 'asked' => array_filter($r->only(self::LEVERS), 'is_scalar')]);
    }

    public function budget(Request $r)
    {
        [$companies, $company, $basis, $year] = $this->budgetOf($r, $r->query());
        $u = $r->user();
        $t = Track::for($u, $company, $basis);
        $b = BudgetPlan::find($company, $basis, $year);
        $open = $b === null ? null : BudgetPlan::open($b);
        $rows = $open === null ? BudgetPlan::inForce($b) : BudgetPlan::rows($open);
        $spread = null;
        if (($total = SalesScreen::word($r->query(), 'total')) !== '' && $t->isOk() && BudgetPlan::mayWrite($u)) {
            try {
                $spread = BudgetPlan::spread($year, $total, $r->query('how') === 'last_year' ? 'last_year' : 'even', $t);
            } catch (ValidationException $e) {
                $bad = implode(' ', array_merge(...array_values($e->errors())));
            }
        }

        return view('companyoutlook.budget', ['companies' => $companies, 'company' => $company, 'basis' => $basis, 'bases' => Outlook::bases($u, $company), 'year' => $year, 'track' => $t, 'budget' => $b, 'open' => $open,
            'rows' => $rows, 'spread' => $spread, 'spread_bad' => $bad ?? null, 'reading' => $t->isOk() ? Outlook::reach($u, $t, false, null, $year) : null,
            'versions' => $versions = $b === null ? collect() : BudgetVersion::where('budget_id', $b->id)->where('state', BudgetVersion::APPROVED)->orderByDesc('number')->get(), 'version_rows' => BudgetPlan::rowsOf($versions->pluck('id')->map('strval')->all()),
            'people' => User::query()->whereIn('id', $b === null ? [] : BudgetVersion::where('budget_id', $b->id)->get(['created_by', 'submitted_by', 'decided_by'])->flatMap(fn ($v) => [$v->created_by, $v->submitted_by, $v->decided_by])->filter()->unique()->all())->pluck('name', 'id'),
            'may_write' => BudgetPlan::mayWrite($u), 'no_decide' => $open === null ? null : BudgetPlan::mayNotDecide($u, $open), 'seen' => $open === null ? '' : BudgetPlan::fingerprint($b, $open)]);
    }

    public function saveBudget(Request $r)
    {
        [, $company, $basis, $year] = $this->budgetOf($r, $r->all());
        $t = Track::for($r->user(), $company, $basis);
        if (! $t->isOk()) return back()->withInput()->with('err', 'لم تُحفظ الموازنة: ' . $t->reason);
        BudgetPlan::save($r->user(), $company, $basis, $year, (string) $t->currency, (array) $r->input('months'), is_string($n = $r->input('note')) ? $n : null, SalesScreen::word($r->all(), 'seen'));

        return $this->toBudget($company, $basis, $year)->with('ok', 'حُفظت المسودة. أرسلها للاعتماد حين تكتمل.');
    }

    public function submitBudget(Request $r)
    {
        [, $company, $basis, $year] = $this->budgetOf($r, $r->all());
        BudgetPlan::submit($r->user(), $this->found($company, $basis, $year), SalesScreen::word($r->all(), 'seen'));

        return $this->toBudget($company, $basis, $year)->with('ok', 'أُرسلت للاعتماد. يعتمدها غيرُ من كتبها.');
    }

    public function decideBudget(Request $r)
    {
        [, $company, $basis, $year] = $this->budgetOf($r, $r->all());
        $b = $this->found($company, $basis, $year);
        $u = $r->user();
        if (SalesScreen::word($r->all(), 'do') === 'return') {
            BudgetPlan::giveBack($u, $b, is_string($w = $r->input('why')) ? $w : '', SalesScreen::word($r->all(), 'seen'));

            return $this->toBudget($company, $basis, $year)->with('ok', 'أُعيدت إلى كاتبها بسببها.');
        }
        BudgetPlan::approve($u, $b, SalesScreen::word($r->all(), 'seen'));

        return $this->toBudget($company, $basis, $year)->with('ok', 'اعتُمدت الموازنة وصارت نافذة.');
    }

    public function floor(Request $r)
    {
        $company = $this->writable($r, Outlook::FORECAST);
        CashFloor::set($r->user(), $company, $r->input('floor'));

        return redirect()->to(route('companyoutlook.index', ['company' => $company]) . '#cash')->with('ok', 'حُفظ الحدّ، وصار القياسُ عليه.');
    }

    public function saveTrial(Request $r)
    {
        $company = $this->writable($r, Outlook::FORECAST);
        try {
            $x = Levers::from($r->only(self::LEVERS));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        }
        Trials::save($r->user(), $company, is_string($n = $r->input('name')) ? $n : '', $x);

        return redirect()->to(route('companyoutlook.index', ['company' => $company, 'basis' => SalesScreen::word($r->all(), 'basis')] + $x->toArray()) . '#try')->with('ok', 'حُفظت التجربة لك وحدَك.');
    }

    public function deleteTrial(Request $r, string $id)
    {
        $company = $this->writable($r, Outlook::FORECAST);
        abort_unless(Trials::delete($r->user(), $company, $id), 404);

        return back()->with('ok', 'حُذفت التجربة.');
    }

    public function followUp(Request $r)
    {
        $d = $r->validate(CompanyCustomersController::RULES);
        $this->writable($r);

        return CompanyCustomersController::opened($this->follow($r)->open($r->user(), $d['company'], $d));
    }

    public function rejectFollowUp(Request $r)
    {
        $d = $r->validate(CompanyCustomersController::REJECT, ['reason.required' => 'اكتب سببَ الرفض']);
        $this->writable($r);

        return CompanyCustomersController::rejected($this->follow($r)->reject($r->user(), $d['company'], $d['reason']));
    }

    private function follow(Request $r): CashFollowUp|BudgetFollowUp
    {
        return $r->query('of') === 'budget' ? new BudgetFollowUp() : new CashFollowUp();
    }

    /** الشركةُ المكتوبةُ في النموذج إن كانت ممّا يفتحه، والميزةُ مفعَّلةٌ لها */
    private function writable(Request $r, ?string $feature = null): string
    {
        $company = SalesScreen::word($r->all(), 'company');
        abort_unless($company !== '' && isset(Outlook::companies($r->user(), $company)[$company]) && ($feature === null || CompanyFeatures::on($feature, $company)), 404);

        return $company;
    }

    /** @param array<string, mixed> $in @return array{0: array<string, string>, 1: string, 2: string, 3: string} الشركاتُ والشركةُ والمؤشّرُ والسنة */
    private function budgetOf(Request $r, array $in): array
    {
        [$companies, $company] = $this->pick($r, $in);
        abort_if($company === '' || ! CompanyFeatures::on(Outlook::BUDGETS, $company), 404);
        abort_if(($why = BudgetPlan::denied($r->user())) !== null, 403, (string) $why);
        $bases = Outlook::bases($r->user(), $company);
        $basis = SalesScreen::word($in, 'basis') ?: (string) array_key_first($bases);
        $year = SalesScreen::word($in, 'year') ?: BudgetPlan::yearOf(now()->toDateString());
        abort_unless(isset($bases[$basis]) && BudgetPlan::isYear($year), 404);

        return [$companies, $company, $basis, $year];
    }

    private function found(string $company, string $basis, string $year): Budget
    {
        return BudgetPlan::find($company, $basis, $year) ?? abort(404);
    }

    private function toBudget(string $company, string $basis, string $year): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('companyoutlook.budget', ['company' => $company, 'basis' => $basis, 'year' => $year]);
    }

    /** @param array<string, mixed>|null $in @return array{0: array<string, string>, 1: string} */
    private function pick(Request $r, ?array $in = null): array
    {
        abort_if(($why = Outlook::denied($r->user())) !== null, 403, (string) $why);
        $companies = Outlook::companies($r->user());
        if ($in !== null && ($asked = SalesScreen::word($in, 'company')) !== '') {
            abort_unless(isset($companies[$asked]), 404);

            return [$companies, $asked];
        }

        return CompanyCustomersController::choose($r, $companies);
    }
}
