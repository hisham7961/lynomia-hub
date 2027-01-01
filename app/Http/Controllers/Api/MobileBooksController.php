<?php

namespace App\Http\Controllers\Api;

use App\Support\Insights\Books\BooksScreen;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Api;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;

/** «دفاتر الشركة» على الجوال: قراءةٌ بقارئ شاشة الويب وبابها واختياراتها نفسِها */
class MobileBooksController extends MobileWorkflowController
{
    /** `GET ops/books` — الربحُ وما لنا وما علينا والنقدُ والتحصيل */
    public function overview(Request $r): Response
    {
        return $this->read($r, function (Books $b, array $p) {
            $list = fn (array $of) => array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => (string) $n], array_keys($of), array_values($of));
            $o = BooksScreen::overview($b, $p['range'], $p['f']['compare']);
            unset($o['profit']['lines'], $o['profit']['columns']);   // سطورُها في `statement/profit`

            return ['companies' => $list($p['companies']), 'periods' => $list(SalesScreen::PERIODS), 'comparisons' => $list(DateRange::MODES),
                'statements' => array_map(fn ($k, $s) => ['key' => $k, 'label' => $s[0], 'about' => $s[1]], array_keys(BooksScreen::statements($b)), array_values(BooksScreen::statements($b)))] + $o;
        });
    }

    /** `GET ops/books/statement/{kind}` */
    public function statement(Request $r, string $kind): Response
    {
        return $this->read($r, fn (Books $b, array $p) => BooksScreen::named($b, $kind) !== null ? ['statement' => Statements::of($b, $kind, $p['range'], $p['f']['compare'])] : null);
    }

    /** `GET ops/books/aging` */
    public function aging(Request $r): Response
    {
        return $this->read($r, function (Books $b, array $p) use ($r) {
            $w = fn (string $k) => SalesScreen::word($r->query(), $k);
            $side = $w('side') ?: 'receivable';
            $party = $w('party') ?: null;
            $bucket = $w('bucket') ?: null;
            if (! isset(Aging::SIDES[$side]) || ($bucket !== null && ! isset(Aging::BUCKETS[$bucket])) || ($party !== null && (! $b->names || preg_match('/^[0-9a-f-]{36}:\d{1,18}$/', $party) !== 1 || ! $b->sources->contains('id', explode(':', $party)[0])))) return null;
            $day = BooksScreen::day($r->query(), $p['range']);
            $by = $party !== null || $bucket !== null || ! $b->names || $w('by') === 'documents' ? 'documents' : 'parties';
            $rows = $by === 'parties' ? Aging::parties($b, $side, $day, self::page($r)) : Aging::documents($b, $side, $day, $party, $bucket, self::page($r));

            return ['summary' => Aging::summary($b, $side, $day), 'by' => $by] + self::rows($rows);
        });
    }

    /** `GET ops/books/lines` — السطورُ خلف `open` من سطرِ قائمة */
    public function lines(Request $r): Response
    {
        return $this->read($r, function (Books $b) use ($r) {
            $open = [];
            foreach (['account', 'section', 'from', 'to', 'cash'] as $k) if (($v = SalesScreen::word($r->query(), $k)) !== '') $open[$k] = $v;
            if (! isset($open['to']) || ! Ledger::isDay($open['to']) || (isset($open['from']) && ! Ledger::isDay($open['from']))) return null;
            $e = LedgerEvidence::page($b, $open, self::page($r));

            return $e === null ? null : array_diff_key($e, ['rows' => 1]) + self::rows($e['rows']);
        });
    }

    /** `GET ops/books/receipts` */
    public function receipts(Request $r): Response
    {
        return $this->read($r, fn (Books $b, array $p) => ['receipts' => Receipts::compare($b, $p['range'], $p['f']['compare'])] + self::rows(Receipts::documents($b, $p['range'], self::page($r))));
    }

    /** @param callable(Books, array<string, mixed>): ?array<string, mixed> $answer null = اختياراتٌ لا تفتح شيئاً */
    private function read(Request $r, callable $answer): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        if (MirrorScope::areaCompanies(Books::AREA, $r->user()) === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $companies = BooksScreen::companies($r->user());
        $pick = BooksScreen::filters($r->query(), $companies);
        if ($pick === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك');
        $b = Books::for($r->user(), $pick['f']['company']);
        try {
            $data = $answer($b, $pick + ['companies' => $companies]);
        } catch (\InvalidArgumentException) {
            $data = null;
        }

        return $data === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات')
            : $this->ok($data + ['filters' => $pick['f'], 'filter_error' => $pick['bad'], 'currency_label' => $b->stop === null ? CurrencyCode::label($b->currency) : null, 'names_visible' => $b->names, 'cash_visible' => $b->cash]);
    }

    private static function page(Request $r): int
    {
        return max(1, min(1_000_000, $r->integer('page', 1)));
    }

    /** @param LengthAwarePaginator<int, array<string, mixed>>|null $p @return array<string, mixed> */
    private static function rows(?LengthAwarePaginator $p): array
    {
        return ['items' => array_values($p?->items() ?? []), 'count' => $p?->total() ?? 0, 'page' => $p?->currentPage() ?? 1, 'pages' => $p?->lastPage() ?? 1];
    }
}
