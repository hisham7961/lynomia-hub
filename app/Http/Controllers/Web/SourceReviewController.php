<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\OneRecord;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Fabric\Identity\DecisionRefused;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Identity\Meeting;
use App\Support\Fabric\Intake\Conflicts;
use App\Support\Fabric\Reconcile\After;
use App\Support\Fabric\Reconcile\ByHand;
use App\Support\Fabric\Reconcile\CaseDesk;
use App\Support\Fabric\Reconcile\ReviewWatch;
use App\Support\Insights\Sales\SalesScreen;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * مراجعةُ المصادر في شاشةٍ واحدة: ما قد يكون شيئاً واحداً وينتظر جواباً، وما لا يتّفق، وما رُبط، وما قُرّر.
 * كلُّ قرارٍ بسببه وعلى ما عُرض، والحكمُ كلُّه في `Desk` و`CaseDesk` و`ByHand`.
 */
class SourceReviewController extends Controller
{
    public const TABS = ['questions' => 'أسئلة الربط', 'cases' => 'ما لا يتفق', 'linked' => 'المربوط', 'decided' => 'ما قُرّر'];

    public function __construct(private readonly Desk $desk, private readonly CaseDesk $cases, private readonly After $after) {}

    public function index(Request $r)
    {
        $companies = $this->companies($r->user());
        $company = SalesScreen::word($r->query(), 'company');
        abort_if($company !== '' && ! isset($companies[$company]), 404);
        $u = $r->user();
        if ($company === '') $company = is_string($c = session('hub.company')) && isset($companies[$c]) ? $c : CaseDesk::whereItWaits($u, array_keys($companies));
        if ($company === '') return view('sourcereview.index', ['companies' => [], 'company' => '']);

        [$asked, $counts, $kinds, $caseKinds] = [Desk::counts($u, $company), CaseDesk::counts($u, $company), Desk::kinds($u, $company), CaseDesk::kinds($u, $company)];
        $tab = SalesScreen::word($r->query(), 'tab');
        if (! isset(self::TABS[$tab])) $tab = array_sum($asked) === 0 && $counts['waiting'] + $counts['unsure'] > 0 ? 'cases' : 'questions';
        $page = max(1, $r->integer('page', 1));
        [$kind, $q, $show] = [SalesScreen::word($r->query(), 'kind'), mb_substr(SalesScreen::word($r->query(), 'q'), 0, 100), SalesScreen::word($r->query(), 'show')];
        if (! in_array($kind, $tab === 'cases' ? $caseKinds : $kinds, true)) $kind = $tab === 'linked' ? (string) ($kinds[0] ?? '') : '';
        if (! isset(CaseDesk::SHOWS[$show])) $show = 'waiting';
        $told = match ($tab) {
            'cases' => $this->cases->list($u, $company, $kind === '' ? null : $kind, $show, $page),
            'linked' => $this->desk->linked($u, $company, $kind, $q, $page),
            'decided' => $this->desk->decided($u, $company, $page),
            default => $this->desk->questions($u, $company, $kind === '' ? null : $kind, $page),
        };
        $keep = array_filter(['company' => $company, 'tab' => $tab, 'kind' => $kind, 'q' => $tab === 'linked' ? $q : '', 'show' => $tab === 'cases' ? $show : ''], static fn (string $one): bool => $one !== '');

        return view('sourcereview.index', [
            'companies' => $companies, 'company' => $company, 'tab' => $tab, 'kind' => $kind, 'q' => $q, 'show' => $show, 'asked' => $asked, 'counts' => $counts, 'keep' => $keep, 'may' => Desk::mayDecide($u, $company),
            'kinds' => $tab === 'cases' ? array_intersect_key(ReconciliationCase::KINDS, array_flip($caseKinds)) : array_intersect_key(FabricEntity::KINDS, array_flip($kinds)),
            'rows' => (new LengthAwarePaginator($told['rows'], $told['all'], $tab === 'cases' ? CaseDesk::PAGE : Desk::PAGE, $told['page']))->withPath(route('sourcereview.index'))->appends($keep),
            'conflicts' => Conflicts::in($company, $u), 'mayJoin' => $tab === 'linked' && $kind === 'customer' && Meeting::may($u, $company),
            'alike' => $tab === 'questions' ? self::alike($told['rows']) : [],
        ]);
    }

    public function case(Request $r, int $id)
    {
        $this->companies($r->user());
        $company = CaseDesk::companyOf($r->user(), $id);
        $case = $company === null ? null : $this->cases->one($r->user(), $company, $id, max(1, $r->integer('page', 1)));
        abort_if($case === null, 404);

        return view('sourcereview.case', ['c' => $case, 'company' => $company, 'companyName' => StoreSales::named([$company])[$company] ?? '',
            'waiting' => (new LengthAwarePaginator($case['waiting'], $case['waiting_all'], CaseDesk::PAGE, $case['page']))->withPath(route('sourcereview.case', $id))]);
    }

    /** سجلٌّ واحدٌ كما قاله مصدرُه، بكلِّ حالاته */
    public function record(Request $r, OneRecord $records)
    {
        $this->companies($r->user());
        $in = $r->query();
        $its = $records->of($r->user(), SalesScreen::word($in, 'dataset'), SalesScreen::word($in, 'source'), SalesScreen::word($in, 'key'), max(1, $r->integer('page', 1)));
        abort_if($its === null, 404);

        return view('sourcereview.record', ['it' => $its, 'companyName' => StoreSales::named([$its['company']])[$its['company']] ?? '',
            'pages' => (new LengthAwarePaginator($its['states'], $its['all'], OneRecord::PAGE, $its['page']))->withPath(route('sourcereview.record'))->appends($r->except('page'))]);
    }

    /** عميلُ متجرٍ وعميلُ أودو جنباً إلى جنب، يختارهما شخص */
    public function join(Request $r, Meeting $meeting)
    {
        $company = SalesScreen::word($r->query(), 'company');
        $companies = $this->companies($r->user());
        abort_unless(isset($companies[$company]) && Meeting::may($r->user(), $company), 404);
        [$order, $partner] = [SalesScreen::word($r->query(), 'order'), SalesScreen::word($r->query(), 'partner')];
        [$n, $q] = [mb_substr(SalesScreen::word($r->query(), 'n'), 0, 60), mb_substr(SalesScreen::word($r->query(), 'q'), 0, 100)];
        $pair = $order === '' || $partner === '' ? null : $meeting->pair($r->user(), $company, $order, $partner);

        return view('sourcereview.join', ['company' => $company, 'companyName' => $companies[$company], 'order' => $order, 'partner' => $partner, 'n' => $n, 'q' => $q, 'pair' => $pair,
            'orders' => $pair === null ? $meeting->orders($r->user(), $company, $n) : [], 'partners' => $pair === null ? $meeting->partners($r->user(), $company, $q) : []]);
    }

    // ── القرارات ──

    public function joinSave(Request $r, Meeting $meeting): RedirectResponse
    {
        $d = $r->validate(['company' => ['required', 'string'], 'order' => ['required', 'string', 'max:300'], 'partner' => ['required', 'string', 'max:80'], 'seen' => ['required', 'string', 'size:32'], 'why' => ['required', 'string', 'max:500']], $this->words() + ['why.required' => 'اكتب كيف عرفت: يبقى مع القرار']);

        return $this->decide($r, $d['company'], fn (User $u): array => [$meeting->sayOne($u, $d['company'], $d['order'], $d['partner'], $d['why'], $d['seen'])], 'رُبطا: هما عميل واحد. يُرجع عنه من «ما قُرّر»');
    }

    public function answer(Request $r): RedirectResponse
    {
        $d = $r->validate($this->rules() + ['question' => ['required', 'integer'], 'seen' => ['required', 'string', 'size:32'], 'is' => ['required', 'in:yes,no']], $this->words());

        return $this->decide($r, $d['company'], fn (User $u): array => [$this->desk->answer($u, $d['company'], (int) $d['question'], $d['is'] === 'yes', (string) ($d['why'] ?? ''), $d['seen'])], self::said($d['is'] === 'yes', 1));
    }

    /** جوابٌ واحدٌ لأسئلةٍ وجدتها قاعدةٌ واحدةٌ بالدليل نفسِه */
    public function answerSeveral(Request $r): RedirectResponse
    {
        $d = $r->validate($this->rules() + ['many' => ['required', 'array', 'max:' . Desk::PAGE], 'many.*' => ['required', 'string', 'size:32'], 'is' => ['required', 'in:yes,no']], $this->words() + ['many.required' => 'اختر سؤالاً واحداً على الأقل']);

        return $this->decide($r, $d['company'], fn (User $u): array => $this->desk->answerSeveral($u, $d['company'], $d['many'], $d['is'] === 'yes', (string) ($d['why'] ?? '')), self::said($d['is'] === 'yes', count($d['many'])));
    }

    public function split(Request $r): RedirectResponse
    {
        $d = $r->validate($this->rules() + ['thing' => ['required', 'integer'], 'seen' => ['required', 'string', 'size:32'], 'links' => ['required', 'array', 'max:50'], 'links.*' => ['integer']], $this->words() + ['links.required' => 'اختر ما يُفصل']);

        return $this->decide($r, $d['company'], fn (User $u): array => [$this->desk->split($u, $d['company'], (int) $d['thing'], array_map(intval(...), array_values($d['links'])), (string) ($d['why'] ?? ''), $d['seen'])], 'فُصل ما اخترته، ولن تعيد قاعدةٌ ربطَه');
    }

    public function undo(Request $r): RedirectResponse
    {
        $d = $r->validate($this->rules() + ['change' => ['required', 'integer'], 'lock' => ['required', 'integer']], $this->words());

        return $this->decide($r, $d['company'], fn (User $u): array => [$this->desk->undo($u, $d['company'], (int) $d['change'], (string) ($d['why'] ?? ''), (int) $d['lock'])], 'رُجع عن القرار');
    }

    public function accept(Request $r, int $id, ByHand $byHand): RedirectResponse
    {
        $d = $r->validate(['seen' => ['required', 'string', 'size:32'], 'why' => ['nullable', 'string', 'max:500']], $this->words());

        return $this->decide($r, CaseDesk::companyOf($r->user(), $id) ?? '', function (User $u) use ($byHand, $id, $d): array {
            $byHand->accept($u, (string) CaseDesk::companyOf($u, $id), $id, (string) ($d['why'] ?? ''), $d['seen']);

            return [];
        }, 'قُبل الفرقُ كما هو. يُفتح من جديدٍ إن تغيّرت مبالغُه');
    }

    public function reopen(Request $r, int $id, ByHand $byHand): RedirectResponse
    {
        $d = $r->validate(['seen' => ['required', 'string', 'size:32'], 'why' => ['nullable', 'string', 'max:500']], $this->words());

        return $this->decide($r, CaseDesk::companyOf($r->user(), $id) ?? '', function (User $u) use ($byHand, $id, $d): array {
            $byHand->reopen($u, (string) CaseDesk::companyOf($u, $id), $id, (string) ($d['why'] ?? ''), $d['seen']);

            return [];
        }, 'فُتحت الحالةُ من جديد');
    }

    /** @param Closure(User): list<FabricEntityChange> $do */
    private function decide(Request $r, string $company, Closure $do, string $done): RedirectResponse
    {
        abort_unless(isset($this->companies($r->user())[$company]), 404);
        try {
            $changes = $do($r->user());
        } catch (DecisionRefused $no) {
            abort_if(in_array($no->status, [403, 404], true), $no->status, $no->getMessage());

            return back()->withInput()->with('err', 'لم يُحفظ: ' . $no->getMessage());
        }
        // ما قُرّر في أشياءَ يغيّر ما يتّفق منها: يُرى أثرُه في الصفحة التالية
        if ($changes !== []) $this->after->deciding($company, $changes);
        ReviewWatch::decided($company);

        return back()->with('ok', $done);
    }

    private static function said(bool $isYes, int $many): string
    {
        return $isYes ? ($many === 1 ? 'رُبطا: يُعدّان واحداً' : "رُبط {$many} منها") : ($many === 1 ? 'سُجّل أنهما اثنان، ولن يُسأل عنهما ثانية' : "سُجّل أنّ {$many} منها اثنان اثنان");
    }

    /**
     * أكبرُ مجموعةٍ في الصفحة يصحّ جوابُها معاً، كما يشترط `Things::several`.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private static function alike(array $rows): array
    {
        $by = [];
        foreach ($rows as $one) if ($one['may_decide'] && $one['against'] === []) $by[implode('|', [$one['kind'], $one['rule'], $one['sureness'], ...array_column($one['for'], 'code')])][] = $one['id'];
        usort($by, static fn (array $a, array $b): int => count($b) <=> count($a));

        return count($by[0] ?? []) > 1 ? $by[0] : [];
    }

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا يراجعه هذا الحساب */
    private function companies(?User $u): array
    {
        abort_if(($why = Desk::denied($u)) !== null, 403, (string) $why);

        return StoreSales::named(FactScope::companies('selling', $u));
    }

    /** @return array<string, list<string>> */
    private function rules(): array
    {
        return ['company' => ['required', 'string'], 'why' => ['nullable', 'string', 'max:500']];
    }

    /** @return array<string, string> */
    private function words(): array
    {
        return ['why.max' => 'السببُ أطولُ من ٥٠٠ حرف', 'seen.size' => 'أعد فتحَ الصفحة ثم أجب', 'seen.required' => 'أعد فتحَ الصفحة ثم أجب'];
    }
}
