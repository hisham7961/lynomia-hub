<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Insights\Books\BooksExport;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\HeldCash;
use App\Support\Metrics\Books\Kinds\KindTotals;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\Books\Statements;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Figure;
use App\Support\Reports\Charts\MoneyCharts;
use App\Support\Reports\Charts\Tiles;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * دفاترُ الشركة: كم ربحنا في الدفاتر ومقابل ماذا، وكم لنا وعلينا ومنذ متى، وكم في الصندوق والبنوك دفتريّاً.
 * الحسابُ كلُّه في `Metrics\Books`، وهنا الاختيارُ والعرض.
 */
class CompanyBooksController extends Controller
{
    public function index(Request $r)
    {
        $p = $this->pick($r);

        $a = $p['books'] === null ? null : BooksScreen::overview($p['books'], $p['range'], $p['f']['compare']);

        return view('companybooks.index', $p + ['a' => $a, 'falls' => array_filter(MoneyCharts::of($a['profit'] ?? []), fn (array $c) => $c['key'] === 'falls')]);
    }

    /** حجزُ نقدٍ أو إنهاؤه */
    public function hold(Request $r)
    {
        $company = SalesScreen::word($r->all(), 'company');
        abort_unless(isset(BooksScreen::companies($r->user())[$company]), 404);
        if (($id = SalesScreen::word($r->all(), 'end')) !== '') {
            abort_unless(\Illuminate\Support\Str::isUuid($id), 404);
            HeldCash::end($r->user(), $company, $id);
        } else {
            abort_unless(HeldCash::mayWrite($r->user()), 403);
            $d = $r->validate(['amount' => ['required'], 'reason' => ['required', \Illuminate\Validation\Rule::in(array_keys(HeldCash::REASONS))], 'note' => ['required', 'string', 'max:300'],
                'from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'before:2100-01-01']],
                ['amount.required' => 'اكتب المبلغ', 'reason.*' => 'اختر السبب', 'note.*' => 'اكتب لماذا وأين، في 300 حرف', 'from.*' => 'اختر أوّلَ يوم', 'until.after_or_equal' => 'آخرُ يومٍ قبل أوّله', 'until.*' => 'آخرُ يومٍ غيرُ صحيح']);
            HeldCash::hold($r->user(), $company, $d + ['until' => null]);
        }

        return redirect()->to(route('companybooks.index', ['company' => $company]) . '#dfr-cash')->with('ok', $id !== '' ? 'انتهى الحجز، وعاد المبلغُ إلى المتاح.' : 'حُجز المبلغ. لا يُعدّ متاحاً هنا ولا في النقد القادم.');
    }

    public function statement(Request $r, string $kind)
    {
        $p = $this->need($r);
        $named = BooksScreen::named($p['books'], $kind);
        abort_if($named === null, 404);
        $s = Statements::of($p['books'], $kind, $p['range'], $p['f']['compare']);

        // «ما الذي أكل الإيراد» في الشاشة الأولى تحت الربح
        return view('companybooks.statement', $p + ['kind' => $kind, 'named' => $named, 'sorts' => isset(KindTotals::SHEETS[$kind]) ? KindTotals::SHEETS[$kind] : null, 's' => $s, 'charts' => array_filter(MoneyCharts::of($s), fn (array $c) => $c['key'] !== 'falls'), 'tiles' => $kind === 'expense_kinds' ? self::tiles($s) : null, 'export' => BooksExport::allowed()]);
    }

    /** حساباتُ المصروف بلاطاً، من سطور القائمة نفسِها @param array<string, mixed> $s @return array<string, mixed>|null */
    private static function tiles(array $s): ?array
    {
        $rows = array_map(fn (array $l) => ['key' => $l['key'], 'label' => $l['label'], 'value' => $l['amounts']['amount'] ?? null, 'open' => $l['open']], array_values(array_filter($s['lines'], fn (array $l) => $l['level'] === 'account')));

        return in_array(null, array_column($rows, 'value'), true) ? null : Tiles::of($rows);   // حسابٌ مجهولٌ مبلغُه: لا «مجموعَ» يُقسم
    }

    public function aging(Request $r)
    {
        $p = $this->need($r);
        $side = $this->side($r);
        $day = BooksScreen::day($r->query(), $p['range']);
        $party = SalesScreen::word($r->query(), 'party') ?: null;
        $bucket = SalesScreen::word($r->query(), 'bucket') ?: null;
        abort_if($party !== null && (! $p['books']->names || preg_match('/^[0-9a-f-]{36}:\d{1,18}$/', $party) !== 1 || ! $p['books']->sources->contains('id', explode(':', $party)[0])), 404);
        abort_if($bucket !== null && ! isset(Aging::BUCKETS[$bucket]), 404);
        // بالأطراف لمن يرى الأسماء، وبالمستندات لغيره ولمن فتح طرفاً أو شريحة
        $by = $party !== null || $bucket !== null || ! $p['books']->names || SalesScreen::word($r->query(), 'by') === 'documents' ? 'documents' : 'parties';
        $page = max(1, min(1_000_000, $r->integer('page', 1)));
        $rows = $by === 'parties' ? Aging::parties($p['books'], $side, $day, $page) : Aging::documents($p['books'], $side, $day, $party, $bucket, $page);
        $name = $party === null ? null : (Aging::partnerName($p['books'], $party));

        return view('companybooks.aging', $p + ['side' => $side, 'day' => $day, 'by' => $by, 'party' => $party, 'partyName' => $name, 'bucket' => $bucket, 's' => Aging::summary($p['books'], $side, $day),
            'rows' => $this->paged($rows, $r), 'export' => BooksExport::allowed()]);
    }

    public function lines(Request $r)
    {
        $p = $this->need($r);
        $open = array_filter(['account' => SalesScreen::word($r->query(), 'account'), 'section' => SalesScreen::word($r->query(), 'section'), 'from' => SalesScreen::word($r->query(), 'from'),
            'to' => SalesScreen::word($r->query(), 'to'), 'cash' => SalesScreen::word($r->query(), 'cash')]);
        foreach (['from', 'to'] as $k) abort_if(isset($open[$k]) && ! \App\Support\Metrics\Books\Ledger::isDay($open[$k]), 404);
        abort_unless(isset($open['to']), 404);
        try {
            $e = LedgerEvidence::page($p['books'], $open, max(1, min(1_000_000, $r->integer('page', 1))));
        } catch (\InvalidArgumentException) {
            abort(404);
        }
        abort_if($e === null, 404);

        return view('companybooks.lines', $p + ['e' => $e, 'open' => $open, 'rows' => $this->paged($e['rows'], $r)]);
    }

    public function receipts(Request $r)
    {
        $p = $this->need($r);

        return view('companybooks.receipts', $p + ['s' => Receipts::compare($p['books'], $p['range'], $p['f']['compare']),
            'rows' => $this->paged(Receipts::documents($p['books'], $p['range'], max(1, min(1_000_000, $r->integer('page', 1)))), $r)]);
    }

    public function export(Request $r, string $what)
    {
        abort_unless(BooksExport::allowed(), 403, 'التصدير يتطلب صلاحية');
        $p = $this->need($r);
        abort_unless(isset(Aging::SIDES[$what]) || BooksScreen::named($p['books'], $what) !== null, 404);
        $company = $p['companies'][$p['f']['company']];
        $none = 'لا أرقامَ متاحةً لتصديرها في هذه الفترة';

        return (isset(Aging::SIDES[$what]) ? BooksExport::aging($p['books'], $what, BooksScreen::day($r->query(), $p['range']), $company)
            : BooksExport::statement($p['books'], $what, $p['range'], $p['f']['compare'], $company)) ?? back()->with('err', isset(Aging::SIDES[$what]) ? $none : Statements::of($p['books'], $what, $p['range'], $p['f']['compare'])['reason'] ?? $none);
    }

    private function side(Request $r): string
    {
        $side = SalesScreen::word($r->query(), 'side') ?: 'receivable';
        abort_unless(isset(Aging::SIDES[$side]), 404);

        return $side;
    }

    /** @return array<string, mixed> */
    private function pick(Request $r): array
    {
        $why = MirrorScope::deniedArea(Books::AREA, $r->user());
        abort_if($why !== null, 403, (string) $why);
        $companies = BooksScreen::companies($r->user());
        $pick = BooksScreen::filters($r->query(), $companies, is_string($c = session('hub.company')) ? $c : null);
        abort_if($pick === null, 404);
        $b = $companies === [] ? null : Books::for($r->user(), $pick['f']['company']);
        $f = $pick['f'];

        return $pick + ['companies' => $companies, 'books' => $b, 'cur' => $b === null || $b->stop !== null ? '' : CurrencyCode::label($b->currency),
            // ما يحمله كلُّ رابطٍ داخل الشاشة كي تبقى الفترةُ والمقارنة
            'keep' => ['company' => $f['company'], 'period' => $f['period'], 'compare' => $f['compare']] + ($f['period'] === 'custom' ? ['from' => $f['from'], 'to' => $f['to'], 'span' => $f['span']] : []),
            'money' => Figure::digits(...)];
    }

    /** @return array<string, mixed> */
    private function need(Request $r): array
    {
        $p = $this->pick($r);
        abort_if($p['books'] === null, 404);

        return $p;
    }

    /** @param LengthAwarePaginator<int, array<string, mixed>>|null $rows @return LengthAwarePaginator<int, array<string, mixed>>|null */
    private function paged(?LengthAwarePaginator $rows, Request $r): ?LengthAwarePaginator
    {
        return $rows?->withPath($r->url())->appends($r->except('page'));
    }
}
