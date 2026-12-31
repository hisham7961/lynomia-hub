<?php

namespace App\Http\Controllers\Web;

use App\Models\Strategy\WatchedPage;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Http\Request;

/** الصفحاتُ التي نراقبها. المنطقُ في `App\Support\Insights\Strategy\Market\Page*` */
class WatchedPageController extends StrategySectionController
{
    protected const SECTION = SectionAccess::MARKET;

    protected const NAMES = ['url' => 'عنوان الصفحة', 'name' => 'اسمها', 'words' => 'ما يهمّك فيها', 'every' => 'موعد القراءة', 'rival' => 'المنافس'];

    /** قواعدُ الصفحة، يقرؤها الجوال @return array<string, list<mixed>> */
    public static function rules(bool $new): array
    {
        return ($new ? ['url' => ['required', 'string', 'max:700']] : []) + ['name' => ['required', 'string', 'max:160'], 'words' => ['nullable', 'string', 'max:160'], 'every' => ['nullable', 'in:day,week'], 'rival' => ['nullable', 'uuid']];
    }

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $pages = $company === null ? [] : PageBook::pages($u, $company);

        return view('market.pages', ['companies' => $companies, 'company' => $company, 'pages' => $pages, 'waiting' => PageBook::waiting($pages), 'used' => $company === null ? 0 : PageWatch::used($company), 'daily' => PageWatch::daily(), 'sees' => RivalBook::seesPrices($u),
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
                PageDesk::done($u, $p, (int) $this->read($r, ['change' => ['required', 'integer', 'min:1']])['change']);

                return $this->back($p, 'سُجّل أنك قرأته');
            case 'look':
                return $this->back($p, PageDesk::look($u, $p));
            case 'task':
                return $this->back($p, PageDesk::task($u, $p)['created'] ? 'فُتحت مهمةٌ لهذه الصفحة' : 'لها مهمةٌ مفتوحة من قبل');
            default:
                abort(422);
        }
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
