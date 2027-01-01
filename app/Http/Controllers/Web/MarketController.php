<?php

namespace App\Http\Controllers\Web;

use App\Support\Insights\Strategy\Market\MarketWatch;
use App\Support\Insights\Strategy\Market\OurOffer;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\RivalAnswers;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** السوقُ والمنافسون. المنطقُ في `App\Support\Insights\Strategy\Market` */
class MarketController extends StrategySectionController
{
    protected const SECTION = SectionAccess::MARKET;

    protected const NAMES = ['name' => 'اسم الصنف', 'size' => 'الحجم', 'period' => 'الدفع', 'country' => 'البلد', 'url' => 'رابط الصنف', 'amount' => 'السعر', 'currency' => 'العملة', 'kind' => 'نوع السعر', 'tax' => 'الضريبة', 'seen_on' => 'اليوم الذي رأيته فيه', 'price_url' => 'رابط السعر',
        'starts_on' => 'يبدأ', 'ends_on' => 'ينتهي', 'note' => 'الملاحظة', 'why' => 'السبب', 'ours' => 'صنفنا', 'our_qty' => 'كميتنا', 'their_qty' => 'كميتهم', 'unit' => 'الوحدة', 'link_note' => 'الملاحظة',
        'answer' => 'الردّ', 'look_on' => 'متى تعود إليه', 'outcome' => 'ما رأيتَه بعده'];

    /** قواعدُ الصنف والسعر، يقرؤها الجوال */
    public static function rules(string $of): array
    {
        $price = fn (string $must) => ['amount' => [...($must === 'required' ? ['required'] : ['nullable']), 'string', StrategyController::NUMBER], 'currency' => [$must, 'nullable', Rule::in(RivalDesk::CURRENCIES)], 'seen_on' => [$must, 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'price_url' => [$must, 'nullable', 'url:http,https', 'max:500'],
            'kind' => ['nullable', Rule::in(array_keys(PriceBeside::KINDS))], 'tax' => ['nullable', Rule::in(array_keys(PriceBeside::TAXES))], 'starts_on' => ['nullable', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'note' => ['nullable', 'string', 'max:500']];
        $item = ['name' => ['required', 'string', 'max:200'], 'size' => ['nullable', 'string', 'max:80'], 'period' => ['required', Rule::in(array_keys(PriceBeside::PERIODS))], 'country' => ['nullable', 'string', 'max:60'], 'url' => ['nullable', 'url:http,https', 'max:500']];

        return match ($of) {
            'price' => $price('required'),
            'item' => $item,
            'item_with_price' => $item + $price('required_with:amount'),
            'link' => ['ours' => ['required', 'string', 'max:60'], 'our_qty' => ['nullable', 'string', StrategyController::NUMBER, 'gt:0'], 'their_qty' => ['nullable', 'string', StrategyController::NUMBER, 'gt:0'], 'unit' => ['nullable', 'string', 'max:30'], 'link_note' => ['nullable', 'string', 'max:300'], 'seen' => ['required', 'string', 'size:40']],
            'answer' => ['answer' => ['required', Rule::in(array_keys(RivalAnswers::ALL))], 'why' => ['required', 'string', 'max:500'], 'look_on' => ['required', 'date_format:Y-m-d', 'after:today', 'before:' . today()->addYear()->toDateString()], 'seen' => ['required', 'string', 'size:40']],
            default => throw new \InvalidArgumentException($of),
        };
    }

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $book = $company === null ? ['rows' => [], 'more' => 0] : RivalBook::items($u, $company);
        $rivals = $company === null ? collect() : RivalBook::rivals($u, $company);

        return view('market.index', ['companies' => $companies, 'company' => $company, 'rows' => $book['rows'], 'more' => $book['more'], 'side' => RivalBook::side($book['rows']), 'gaps' => RivalBook::gaps($book['rows']), 'rivals' => $rivals, 'reader' => $u,
            'mayWrite' => $company !== null && SectionAccess::mayWrite(self::SECTION, $u, $company)]);
    }

    public function rival(Request $r, string $id)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        abort_if($company === null, 404);
        $rival = RivalBook::rival($u, $company, $id);
        $mayWrite = SectionAccess::mayWrite(self::SECTION, $u, $company);
        $book = RivalBook::items($u, $company, $id);
        // ما نبيعه قائمةٌ طويلة: تُقرأ للصنف الذي يُربط وحدَه
        $linking = old('do') === 'link' ? hub_str(old('item')) : hub_str($r->query('link'));

        return view('market.rival', ['companies' => $companies, 'company' => $company, 'rival' => $rival, 'name' => RivalBook::name($u, $rival), 'undated' => RivalBook::undated($u, $rival), 'mayWrite' => $mayWrite, 'mayPrice' => $mayWrite && RivalDesk::writesPrices($u),
            'sees' => RivalBook::seesPrices($u), 'linking' => $linking, 'options' => $linking === '' ? [] : OurOffer::options($u, $company), 'mayTask' => hub_can($u, 'tasks', 'a'), 'pages' => PageBook::pages($u, $company, $id, $book['rows']), 'answers' => RivalAnswers::of($u, $book['rows']), 'answering' => RivalAnswers::areReady()] + $book);
    }

    public function act(Request $r)
    {
        $u = $this->reader($r);
        $do = hub_str($r->input('do'));
        if ($do === 'add') {
            [, $company] = $this->companies($r, $u);
            $rival = $this->read($r, ['rival' => ['required', 'uuid']])['rival'];
            abort_if($company === null, 404);
            $i = RivalDesk::add($u, $company, $rival, $this->read($r, self::rules('item_with_price')));

            return $this->back($i, 'أُضيف الصنف');
        }
        $i = RivalDesk::item($u, $this->read($r, ['item' => ['required', 'uuid']])['item']);
        $said = match ($do) {
            'edit' => $this->did(fn () => RivalDesk::edit($u, $i, $this->read($r, self::rules('item'))), 'حُفظ التعديل'),
            'price' => $this->did(fn () => RivalDesk::price($u, $i, $this->read($r, self::rules('price'))), 'سُجّل السعر'),
            'withdraw' => $this->did(fn () => RivalDesk::withdraw($u, $i, (int) $this->read($r, ['price' => ['required', 'integer']])['price'], $this->read($r, ['why' => ['required', 'string', 'max:300']])['why']), 'سُحب السعر، ويبقى في تاريخه بسبب سحبه'),
            'link' => $this->did(function () use ($r, $u, $i) {
                $in = $this->read($r, self::rules('link'));
                RivalDesk::link($u, $i, $in['ours'], $in, $in['seen']);
            }, 'رُبط الصنفان'),
            'unlink' => $this->did(fn () => RivalDesk::unlink($u, $i), 'فُكّ الربط'),
            'state' => $this->did(fn () => RivalDesk::state($u, $i, $this->read($r, ['state' => ['required', 'in:shown,gone,dropped']])['state']), 'حُفظ'),
            'answer' => $this->did(fn () => RivalAnswers::choose($u, $i, $this->read($r, self::rules('answer'))), 'سُجّل الردّ. يُذكَّر به من اختاره في يومه.'),
            'answered' => $this->did(function () use ($r, $u, $i) {
                $in = $this->read($r, ['reply' => ['required', 'uuid'], 'to' => ['required', 'in:done,looked,dropped'], 'outcome' => ['nullable', 'string', 'max:500']]);
                RivalAnswers::turn($u, $i, $in['reply'], $in['to'], $in['outcome'] ?? null);
            }, 'حُفظ'),
            'task' => MarketWatch::task($u, $i, 'افتح الصفحةَ وانظر السعرَ وسجّله بيومه ورابطه.')['created'] ? 'فُتحت مهمةٌ لهذا الصنف' : 'له مهمةٌ مفتوحة من قبل',
            default => abort(422),
        };

        return $this->back($i, $said);
    }

    private function did(callable $do, string $said): string
    {
        $do();

        return $said;
    }

    private function back(\App\Models\Strategy\CompetitorItem $i, string $said)
    {
        return redirect()->to(route('market.rival', ['id' => $i->competitor_id, 'company' => $i->company_id]) . '#i-' . $i->id)->with('ok', $said);
    }
}
