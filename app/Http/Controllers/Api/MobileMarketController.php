<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\MarketController;
use App\Http\Controllers\Web\MarketEntryController;
use App\Http\Controllers\Web\WatchedPageController;
use App\Models\Strategy\Market;
use App\Models\User;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Gaps;
use App\Support\Insights\Strategy\Entry\Partners;
use App\Support\Insights\Strategy\Entry\Places;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\RivalAnswers;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * السوقُ على الجوال: أسعارُ المنافسين بيومها ورابطها بجانب أسعارنا، وما تغيّر في الصفحات المراقَبة، والأسواقُ التي
 * ندرسها. ويُسجَّل منه سعرٌ رُئي وخبرٌ قُرئ وقرارُ الدخول، وما عدا ذلك يُكتب في الويب.
 */
class MobileMarketController extends MobileSectionController
{
    /** غرضُ تأكيد الهوية لقرار «ندخل» */
    public const STEPUP_ENTER = 'action:competitors:enter_market';

    private const PARTS = ['unknown' => 'ما لا نعرفه', 'assumed' => 'ما نفترضه', 'known' => 'ما نعرفه'];

    /** `GET ops/strategy/market?company=` */
    public function market(Request $r): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $book = RivalBook::items($u, $at['company']);
        $side = RivalBook::side($book['rows']);
        $of = collect($book['rows'])->groupBy('rival_id');

        return $this->ok($at + ['sentence' => RivalBook::sentence($side['offers']), 'prices_hidden' => ! RivalBook::seesPrices($u), 'price_days' => PriceBeside::maxAge(), 'gaps' => RivalBook::gaps($book['rows']),
            'offers' => array_map(fn (array $o) => ['ours' => self::only((array) self::ours($o['ours']), 'module', 'id', 'name', 'price', 'price_why', 'period_label'), 'among' => $o['among'] === null ? null : ['count' => $o['among']['count'], 'middle' => self::money($o['among']['middle']), 'low' => self::money($o['among']['low']), 'high' => self::money($o['among']['high'])], 'items' => array_map(fn (array $i) => self::item($i), $o['items'])], $side['offers']),
            'loose' => array_map(fn (array $i) => self::item($i), $side['loose']), 'more' => $book['more'],
            'rivals' => RivalBook::rivals($u, $at['company'])->map(fn ($c) => self::rivalHead($u, $c) + ['items' => count($of[$c->id] ?? []), 'last_seen_on' => collect($of[$c->id] ?? [])->max(fn (array $i) => $i['price']['seen_on'] ?? null)])->values()->all(),
            'may_price' => self::prices($u, $at['company'])]);
    }

    /** `GET ops/strategy/market/rivals/{id}?company=` */
    public function rival(Request $r, string $id): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $c = $this->found(fn () => RivalBook::rival($u, $at['company'], $id));
        $book = RivalBook::items($u, $at['company'], $id);
        $answers = RivalAnswers::of($u, $book['rows']);

        return $this->ok($at + self::rivalHead($u, $c) + ['prices_hidden' => ! RivalBook::seesPrices($u), 'items' => array_map(fn (array $i) => self::item($i, true) + self::ahead($i, $answers[$i['id']] ?? []), $book['rows']), 'more' => $book['more'],
            'pages' => array_map(self::page(...), PageBook::pages($u, $at['company'], $id, $book['rows'])), 'may_price' => self::prices($u, $at['company'])]);
    }

    /** `POST ops/strategy/market/items/{id}/prices` — سعرٌ رآه الآن */
    public function price(Request $r, string $id): Response
    {
        $u = $this->reader($r);
        $i = $this->found(fn () => RivalDesk::item($u, $id));
        SectionAccess::demandWrite(self::SECTION, $u, $i->company_id);
        abort_unless(RivalDesk::writesPrices($u), 403, 'أسعارُ المنافسين محجوبةٌ عن دورك أو للقراءة فقط');

        return $this->idempotent($r, function () use ($r, $u, $i): Response {
            $p = RivalDesk::price($u, $i, MarketController::typed($r, MarketController::rules('price')));

            return $this->ok(['price_id' => $p->id, 'item' => self::item(RivalBook::items($u, $i->company_id, $i->competitor_id, $i->id)['rows'][0], true)], 201);
        });
    }

    /** `GET ops/strategy/market/pages?company=` */
    public function pages(Request $r): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);

        return $this->ok($at + ['text_hidden' => ! RivalBook::seesPrices($u), 'items' => array_map(self::page(...), PageBook::pages($u, $at['company'])), 'may_read' => SectionAccess::mayWrite(self::SECTION, $u, $at['company'])]);
    }

    /** `POST ops/strategy/market/pages/{id}/read` — قُرئ ما تغيّر حتى هذا الخبر، وما بعده يبقى */
    public function pageRead(Request $r, string $id): Response
    {
        $u = $this->reader($r);
        $p = $this->found(fn () => PageBook::page($u, $id));
        SectionAccess::demandWrite(self::SECTION, $u, $p->company_id);

        return $this->idempotent($r, function () use ($r, $u, $p): Response {
            PageDesk::done($u, $p, (int) WatchedPageController::typed($r, ['change' => ['required', 'integer', 'min:1']])['change']);

            return $this->ok(self::page(collect(PageBook::pages($u, $p->company_id, $p->competitor_id))->firstWhere('id', $p->id) ?? abort(404)));
        });
    }

    /** `GET ops/strategy/markets?company=` */
    public function markets(Request $r): Response
    {
        $u = $this->reader($r);
        $at = $this->chosen($r, $u);
        $all = EntryBook::markets($u, $at['company']);

        return $this->ok($at + ['items' => array_map(fn (array $m) => self::head($m) + ['paper' => $m['paper'] === null ? null : self::brief($m['paper'])], $all['rows']), 'more' => $all['more'],
            'places' => array_map(fn (array $p) => self::only($p, 'country', 'name', 'again') + ['reasons' => $p['reasons']], Places::of($u, $at['company'])['new'])]);
    }

    /** `GET ops/strategy/markets/{id}` */
    public function entry(Request $r, string $id): Response
    {
        $u = $this->reader($r);

        return $this->ok(self::whole($u, $this->found(fn () => EntryBook::market($u, $id))));
    }

    /** `POST ops/strategy/markets/{id}/decision` — الحقُّ أولاً، ثم تأكيدُ الهوية لمن يكتب «ندخل»، ثم ما كُتب */
    public function decide(Request $r, string $id): Response
    {
        $u = $this->reader($r);
        $m = $this->found(fn () => EntryBook::market($u, $id));
        $verdict = MarketEntryController::typed($r, ['verdict' => ['required', Rule::in(array_keys(EntryBook::VERDICTS))]])['verdict'];
        EntryDesk::demandRight($u, $m, $verdict);
        if ($verdict === 'go' && ($stop = $this->requireStepUp($r, self::STEPUP_ENTER))) return $stop;

        return $this->idempotent($r, function () use ($r, $u, $m, $verdict): Response {
            $in = MarketEntryController::typed($r, MarketEntryController::rules('decision'));
            EntryDesk::decide($u, $m, $verdict, $in['why'], $in['due'] ?? null, $in['seen']);

            return $this->ok(self::whole($u, $m->refresh()), 201);
        });
    }

    private static function prices(User $u, string $company): bool
    {
        return SectionAccess::mayWrite(self::SECTION, $u, $company) && RivalDesk::writesPrices($u);
    }

    /** @return array<string, mixed> */
    private static function rivalHead(User $u, object $c): array
    {
        return ['id' => (string) $c->id, 'name' => RivalBook::name($u, $c), 'status' => $c->status, 'market' => $c->market, 'undated' => RivalBook::undated($u, $c)];
    }

    /** صنفُ منافس @param array<string, mixed> $i من `RivalBook::items` @return array<string, mixed> */
    private static function item(array $i, bool $history = false): array
    {
        [$b, $m] = [$i['beside'], $i['moved']];

        return self::only($i, 'id', 'name', 'size', 'period', 'period_label', 'country', 'url', 'state', 'state_on', 'rival_id', 'rival')
            + ['price' => self::priced($i['price']), 'price_hidden' => $i['hidden'], 'moved' => $m === null ? null : ['was' => self::money($m['was']), 'was_on' => $m['was_on'], 'on' => $m['on'], 'percent' => $m['percent']], 'ours' => self::ours($i['ours']),
                'beside' => $b === null ? null : ['compared' => $b['ok'], 'said' => $b['ok'] ? RivalBook::say((string) $b['percent']) : 'لا يُقارن', 'why' => $b['why'], 'notes' => $b['notes'], 'theirs' => self::money($b['theirs']), 'percent' => $b['percent']]]
            + ($history ? ['history' => array_map(self::priced(...), $i['history'])] : []);
    }

    /** ما يُتوقَّع من سعره وما رُدّ به عليه، للقراءة: الردُّ يُكتب في الويب @param array<string, mixed> $i @param list<array<string, mixed>> $answers @return array<string, mixed> */
    private static function ahead(array $i, array $answers): array
    {
        $span = fn (array $m) => ['low' => self::money($m['low']), 'high' => self::money($m['high'])];
        $a = $i['ahead'];

        return ['ahead' => $a === null ? null : self::only($a, 'state', 'said', 'basis', 'missing') + ['months' => array_map(fn (array $m) => ['month' => $m['month'], 'expected' => self::money($m['value'])] + $span($m), $a['months'])],
            'answers' => array_map(fn (array $x) => self::only($x, 'id', 'name', 'why', 'beware', 'success', 'state', 'state_label', 'by', 'on', 'look_on', 'due', 'done_on', 'outcome') + ['price_then' => self::money($x['was']),
                'came' => array_map(fn (array $c) => ['month' => $c['month'], 'expected' => self::money($c['said']), 'seen' => self::money($c['seen']), 'within' => $c['within']] + $span($c), $x['came'])], $answers)];
    }

    /** @param array<string, mixed>|null $p @return array<string, mixed>|null */
    private static function priced(?array $p): ?array
    {
        return $p === null ? null : ['money' => self::money($p['money'])] + self::only($p, 'id', 'kind', 'kind_label', 'tax_label', 'seen_on', 'age', 'starts_on', 'ends_on', 'url', 'note', 'by', 'not_now', 'withdrawn');
    }

    /** ما يقابله عندنا: مربوطٌ يُقرأ، أو مربوطٌ بما حُذف أو بما لا يقرؤه @param array<string, mixed>|null $o @return array<string, mixed>|null */
    private static function ours(?array $o): ?array
    {
        if ($o === null) return null;
        $o = ['state' => isset($o['key']) ? 'linked' : (isset($o['gone']) ? 'gone' : 'hidden'), 'price' => self::money($o['price'] ?? null), 'price_why' => $o['why'] ?? null] + $o;
        $keys = ['state', 'module', 'id', 'name', 'price', 'price_why', 'period_label', 'our_qty', 'their_qty', 'unit', 'note', 'by', 'on'];

        return self::only($o, ...$keys) + array_fill_keys($keys, null);
    }

    /** صفحةٌ مراقَبة. وما في `added` و`was` نصٌّ من خارج Hub @param array<string, mixed> $p من `PageBook::pages` @return array<string, mixed> */
    private static function page(array $p): array
    {
        return self::only($p, 'id', 'name', 'url', 'site', 'words', 'every', 'on', 'rival_id', 'rival', 'state', 'said', 'miss', 'read_on', 'waiting')
            + ['prices' => $p['items'], 'news' => array_map(fn (array $n) => self::only($n, 'id', 'kind', 'said', 'seen_on', 'added', 'was', 'more', 'done'), $p['news'])];
    }

    /** @param array<string, mixed> $m @return array<string, mixed> */
    private static function head(array $m): array
    {
        return self::only($m, 'id', 'company_id', 'name', 'country', 'about', 'buyers', 'buyers_label', 'state', 'state_why', 'state_on', 'said') + ['counts' => $m['tally']];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private static function brief(array $p): array
    {
        return self::only($p, 'id', 'version', 'on', 'verdict', 'verdict_label', 'decided_on', 'moved');
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private static function paper(array $p): array
    {
        return self::brief($p) + self::only($p, 'offer', 'asks', 'stops', 'note', 'by', 'stood', 'stood_said', 'decided_by') + ['decision' => $p['decision'] === null ? null : self::only($p['decision'], 'id', 'name')];
    }

    /** ورقةُ السوق كما تُقرأ: ما لا نعرفه أولاً، ثم ما نفترضه، ثم ما نعرفه بمصدره @return array<string, mixed> */
    private static function whole(User $u, Market $m): array
    {
        $x = EntryBook::page($u, $m);
        $gaps = Gaps::of($u, $m);
        $p = $x['paper'];
        $fact = fn (array $f) => self::only($f, 'id', 'said', 'kind', 'kind_label', 'source', 'url', 'seen_on', 'by');
        $ask = fn (array $q) => self::only($q, 'key', 'ask', 'state', 'state_label') + ['lines' => array_map(fn (array $l) => self::only($l, 'state', 'state_label') + ['facts' => array_map($fact, $l['facts'])], $q['lines'])];

        return self::head($x['market'] + ['tally' => $x['tally'], 'said' => $x['said']]) + ['parts' => array_map(fn (string $k, string $n) => ['key' => $k, 'label' => $n, 'questions' => array_map($ask, $x['parts'][$k])], array_keys(self::PARTS), array_values(self::PARTS)),
            'paper' => $p === null ? null : self::paper($p), 'older' => array_map(self::paper(...), $x['older']), 'rivals' => $x['rivals'], 'official' => $x['official'],
            'gaps' => array_map(fn (array $g) => self::only($g, 'id', 'kind', 'kind_label', 'said', 'offer', 'source', 'url', 'seen_on', 'stands', 'by'), $gaps['kept']), 'found_gaps' => array_map(fn (array $g) => self::only($g, 'kind', 'kind_label', 'said', 'source', 'url', 'seen_on'), $gaps['found']),
            'partners' => array_map(fn (array $p) => self::only($p, 'id', 'name', 'role', 'role_label', 'source', 'url', 'seen_on', 'note', 'state', 'state_label', 'why', 'left', 'lapsed') + ['checks' => array_map(fn (array $c) => self::only($c, 'key', 'label', 'state', 'said', 'paper', 'until'), $p['checks'])], Partners::of($m)), 'decide' => self::verdicts($u, $m, $p) + ['seen' => $x['seen']]];
    }

    /** ما يكتبه هذا الحسابُ من قرارٍ الآن، ولِمَ لا يكتب غيرَه @param array<string, mixed>|null $p @return array{may: list<string>, why_not: ?string, go_why_not: list<string>} */
    private static function verdicts(User $u, Market $m, ?array $p): array
    {
        $no = match (true) {
            $m->state !== 'open' => 'تركنا هذا السوق',
            $p === null => 'لم تُكتب ورقةُ الدخول بعد',
            $p['verdict'] !== null => "قُرّر في النسخة {$p['version']}",
            $p['moved'] !== [] => 'تغيّر ما نعرفه بعد كتابة الورقة، والقرارُ يُبنى على نسخةٍ جديدة منها',
            default => null,
        };
        $by = $no !== null ? [] : EntryDesk::writers($m->id);
        $may = $no !== null || $p === null ? [] : array_values(array_filter(array_keys(EntryBook::VERDICTS), fn (string $v) => EntryDesk::decides($u, $by, $v)));
        if ($may === []) return ['may' => [], 'why_not' => $no ?? 'القرارُ لمن يضيف في سجل القرارات', 'go_why_not' => []];
        $go = in_array('go', $may, true) ? $p['blocks'] : ['«ندخل» لمن يحمل رايةَ الاعتماد ولم يكتب في هذا السوق'];

        return ['may' => $go === [] ? $may : array_values(array_diff($may, ['go'])), 'why_not' => null, 'go_why_not' => $go];
    }
}
