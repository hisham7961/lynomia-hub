<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Marketing\MarketDesk;
use App\Support\Marketing\MarketScope;
use App\Support\Marketing\MarketScreen;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** الحملاتُ والتجارب على الجوال: قارئُ شاشة الويب وبابُها وكاتبُها نفسُها */
class MobileMarketingController extends MobileWorkflowController
{
    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{marketing: bool} */
    public static function access(User $u): array
    {
        return ['marketing' => MarketScope::companies($u) !== []];
    }

    /** `GET ops/marketing?company=&page=` */
    public function campaigns(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $all = MarketScope::companies($r->user());
        if ($all === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $pick = SalesScreen::word($r->query(), 'company') ?: (string) array_key_first($all);
        if (! isset($all[$pick])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');

        return $this->ok(['company' => $pick, 'companies' => array_map(fn ($k, $v) => ['key' => (string) $k, 'label' => $v], array_keys($all), $all)] + MarketScreen::company($r->user(), $pick, max(1, (int) hub_str($r->query('page')))));
    }

    /** `GET ops/marketing/campaigns/{id}?no=` */
    public function campaign(Request $r, string $id): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $c = MarketScope::campaign($r->user(), $id);
        if ($c === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
        $s = MarketScreen::campaign($r->user(), $c, trim(hub_str($r->query('no'))));
        $bare = fn (?array $d) => $d === null ? null : array_diff_key($d, ['url' => 1]);   // بلا روابط الويب

        return $this->ok(['links' => array_map(fn (array $l) => ['doc' => $bare($l['doc'])] + $l, $s['links']), 'offered' => array_map(fn (array $of) => array_map($bare, $of), $s['offered'])] + $s);
    }

    /** `GET ops/marketing/experiments/{id}` */
    public function experiment(Request $r, string $id): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $e = MarketScope::experiment($r->user(), $id);

        return $e === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود') : $this->ok(MarketScreen::experiment($r->user(), $e));
    }

    /** `POST ops/marketing` — وجوابُه قولُه ومعرّفُ ما كُتب: تُعاد القراءةُ بعدَه */
    public function write(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;
        if (! MarketScope::mayWrite($r->user())) return Api::error(Api::FORBIDDEN, 403, 'يكتب في التسويق من يعدّل المنشوراتِ وما صُرف عليها');
        $in = $r->validate(MarketDesk::rules());

        return $this->idempotent($r, function () use ($r, $in): Response {
            $done = MarketDesk::act($r->user(), $in);

            return $this->ok(['message' => $done['say'], 'campaign' => $done['campaign'], 'experiment' => $done['experiment']]);
        });
    }

    private function door(Request $r): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return ($why = MarketScope::denied($r->user())) === null ? null : Api::error(Api::FORBIDDEN, 403, $why);
    }
}
