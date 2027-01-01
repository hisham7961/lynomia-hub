<?php

namespace App\Http\Controllers\Web;

use App\Models\Strategy\Market;
use App\Models\Strategy\WatchedPage;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageFinds;
use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Research\Search\FindsPages;
use Illuminate\Http\Request;

/** الصفحاتُ التي نراقبها. المنطقُ في `App\Support\Insights\Strategy\Market\Page*` */
class WatchedPageController extends StrategySectionController
{
    protected const SECTION = SectionAccess::MARKET;

    protected const NAMES = ['url' => 'عنوان الصفحة', 'name' => 'اسمها', 'words' => 'ما يهمّك فيها', 'every' => 'موعد القراءة', 'rival' => 'المنافس', 'within' => 'صفحاتٌ أخرى', 'why' => 'السبب', 'item' => 'الصنف', 'currency' => 'العملة', 'passage' => 'الكلام المقتبس', 'question' => 'السؤال', 'market' => 'السوق', 'number' => 'الرقم', 'number_to' => 'إلى', 'counts' => 'ماذا يعدّ الرقم', 'year' => 'العام', 'line' => 'سطر الصفحة', 'amount' => 'السعر', 'for' => 'لأيِّ شيءٍ السعر', 'unit' => 'الوحدة'];

    /** قواعدُ الصفحة، يقرؤها الجوال @return array<string, list<mixed>> */
    public static function rules(bool $new): array
    {
        return ($new ? ['url' => ['required', 'string', 'max:700']] : []) + ['name' => ['required', 'string', 'max:160'], 'words' => ['nullable', 'string', 'max:160'], 'every' => ['nullable', 'in:day,week'], 'rival' => ['nullable', 'uuid'], 'facts' => ['nullable', 'in:0,1'], 'within' => ['nullable', 'integer', 'between:0,' . PageFinds::WITHIN]];
    }

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $pages = $company === null ? [] : PageBook::pages($u, $company);

        $finds = PageFinds::of($u, array_column(array_filter($pages, static fn (array $p) => $p['facts'] && $p['on']), 'id'));

        return view('market.pages', ['finds' => $finds, 'theirs' => $finds === [] ? [] : PageFinds::items((string) $company), 'reads' => PageFinds::ready(), 'searches' => app()->bound(FindsPages::class), 'companies' => $companies, 'company' => $company, 'pages' => $pages, 'waiting' => PageBook::waiting($pages), 'used' => $company === null ? 0 : PageWatch::used($company), 'daily' => PageWatch::daily(), 'sees' => RivalBook::seesPrices($u),
            'rivals' => $company === null ? collect() : RivalBook::rivals($u, $company)->mapWithKeys(fn ($c) => [$c->id => RivalBook::name($u, $c)]), 'mayWrite' => $company !== null && SectionAccess::mayWrite(self::SECTION, $u, $company), 'mayTask' => hub_can($u, 'tasks', 'a'),
            // من زرِّ «راقب هذه الصفحة»: ما يُملأ به النموذجُ ولا يُحفظ وحدَه
            'fill' => array_map(fn ($k) => mb_substr(hub_str($r->query($k)), 0, 700), ['url' => 'url', 'name' => 'name', 'rival' => 'rival'])]);
    }

    public function act(Request $r)
    {
        $u = $this->reader($r);
        $do = hub_str($r->input('do'));
        if ($do === 'add') {
            [, $company] = $this->companies($r, $u);
            abort_if($company === null, 404);
            $p = PageDesk::add($u, $company, $this->read($r, self::rules(true)));

            return $this->back($p, 'أُضيفت الصفحة. ' . PageDesk::look($u, $p, false));
        }
        $p = PageBook::page($u, $this->read($r, ['page' => ['required', 'uuid']])['page']);
        switch ($do) {
            case 'edit':
                PageDesk::edit($u, $p, $this->read($r, self::rules(false)));

                return $this->back($p, 'حُفظت الصفحة.' . $this->due($u, $p));
            case 'on':
            case 'off':
                PageDesk::turn($u, $p, $do);

                return $this->back($p, $do === 'off' ? 'توقّفت المراقبة. ويبقى ما سُجّل.' : 'عادت المراقبة.' . $this->due($u, $p));
            case 'done':
                PageDesk::done($u, $p, (int) $this->read($r, ['change' => ['required', 'integer', 'min:1', 'max:999999999999999999']])['change']);

                return $this->back($p, 'سُجّل أنك قرأته');
            case 'accept':
                PageFinds::accept($u, $p, $this->read($r, ['fact' => ['required', 'uuid']])['fact'], $this->read($r, ['seen' => ['required', 'string', 'size:64'], 'item' => ['nullable', 'uuid'], 'name' => ['nullable', 'string', 'max:200']]));

                return $this->back($p, 'كُتب السعرُ في سجلِّ المنافس بيومه ورابطه');
            case 'refuse':
                PageFinds::refuseOne($u, $p, $this->read($r, ['fact' => ['required', 'uuid']])['fact'], $this->read($r, ['seen' => ['required', 'string', 'size:64']])['seen'], $this->read($r, ['why' => ['required', 'string', 'max:300']])['why']);

                return $this->back($p, 'رُدّ، ولا يُقترح ثانيةً ما دامت الصفحةُ تقوله كما هو');
            case 'write':
                PageFinds::write($u, $p, $this->read($r, ['version' => ['required', 'integer', 'min:1', 'max:999999999999999999'], 'line' => ['required', 'integer', 'min:0', 'max:60000'], 'item' => ['nullable', 'uuid'], 'name' => ['nullable', 'string', 'max:200'], 'for' => ['required', 'in:' . implode(',', array_keys(PageFinds::FOR))], 'unit' => ['nullable', 'string', 'max:40']]
                    + array_intersect_key(MarketController::rules('price'), ['amount' => 1, 'currency' => 1])));

                return $this->back($p, 'كُتب السعرُ كما كتبته، ومعه سطرُ الصفحة ويومُه');
            case 'quote':
                $fact = MarketEntryController::rules('fact');
                $m = PageFinds::quote($u, $p, $this->read($r, ['version' => ['required', 'integer', 'min:1', 'max:999999999999999999'], 'market' => ['required', 'uuid'], 'passage' => ['required', 'string', 'max:600']] + array_intersect_key($fact, array_flip(['question', 'number', 'number_to', 'currency', 'counts', 'year']))));

                return redirect()->route('markets.show', $m->id)->with('ok', 'حُفظ الجوابُ بكلام الصفحة ورابطها ويوم قراءتها');
            case 'look':
                return $this->back($p, PageDesk::look($u, $p));
            case 'task':
                return $this->back($p, PageDesk::task($u, $p)['created'] ? 'فُتحت مهمةٌ لهذه الصفحة' : 'لها مهمةٌ مفتوحة من قبل');
            default:
                abort(422);
        }
    }

    /** نصُّ الصفحة كما قرأناه، يقتبس منه من يكتب جواباً عن سوق */
    public function text(Request $r, string $id, string $version)
    {
        $u = $this->reader($r);
        $p = PageBook::page($u, $id);

        return view('market.page_text', ['p' => $p, 'v' => PageFinds::text($u, $p, $version), 'mayWrite' => SectionAccess::mayWrite(self::SECTION, $u, $p->company_id), 'markets' => Market::query()->where('company_id', $p->company_id)->where('state', 'open')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all()]);
    }

    /** ما حان موعدُه بعد الحفظ يُقرأ الآن */
    private function due(\App\Models\User $u, WatchedPage $p): string
    {
        $p->refresh();

        return $p->state === 'on' && $p->next_at !== null && ! $p->next_at->isFuture() ? ' ' . PageDesk::look($u, $p, false) : '';
    }

    private function back(WatchedPage $p, string $said)
    {
        return redirect()->to(PageWatch::link($p))->with('ok', $said);
    }
}
