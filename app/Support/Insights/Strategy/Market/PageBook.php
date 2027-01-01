<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorPrice;
use App\Models\Strategy\WatchedPage;
use App\Models\Strategy\WatchedPageChange;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\WebHost;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use App\Support\Research\Rules\Sites;
use Illuminate\Support\Facades\DB;

/**
 * الصفحاتُ المراقَبة كما يراها هذا القارئ. صفحةُ منافسٍ لا يقرؤه لا تظهر له، ومن حُجبت عنه أسعارُ المنافسين لا يرى
 * نصَّ ما تغيّر: قد يكون هو السعر.
 */
final class PageBook
{
    /** ما يُعرض من أخبار الصفحة الواحدة، وما قبله يُقال عددُه */
    private const NEWS = 5;

    public static function sees(User $u, WatchedPage $p): bool
    {
        return SectionAccess::mayRead(SectionAccess::MARKET, $u, $p->company_id) && ($p->competitor_id === null || RivalBook::rivals($u, $p->company_id)->contains('id', $p->competitor_id));
    }

    /** الصفحةُ لمن يراها، أو ٤٠٤ */
    public static function page(User $u, string $id): WatchedPage
    {
        $p = WatchedPage::query()->find($id);
        if ($p === null || ! self::sees($u, $p)) abort(404);

        return $p;
    }

    /**
     * @param  list<array<string, mixed>>|null  $items  أصنافُ الشركة كما قرأها `RivalBook::items`، إن كانت بيد من يسأل
     * @return list<array<string, mixed>> ما ينتظر قارئاً أولاً، ثم ما لا يُقرأ
     */
    public static function pages(User $u, string $companyId, ?string $competitorId = null, ?array $items = null): array
    {
        if (! SectionAccess::mayRead(SectionAccess::MARKET, $u, $companyId)) return [];
        $rivals = RivalBook::rivals($u, $companyId)->keyBy('id');
        $q = WatchedPage::query()->where('company_id', $companyId);
        if ($competitorId !== null) $q->where('competitor_id', $competitorId);
        $q->orderBy('name')->orderBy('id');
        $pages = $q->get()->filter(fn (WatchedPage $p) => $p->competitor_id === null || isset($rivals[$p->competitor_id]))->values();
        if ($pages->isEmpty()) return [];

        $sees = RivalBook::seesPrices($u);
        $news = self::news($pages->pluck('id')->all());
        $open = WatchedPageChange::query()->whereIn('page_id', $pages->pluck('id'))->whereNull('done_at')->selectRaw('page_id, count(*) as n')->groupBy('page_id')->pluck('n', 'page_id');
        $people = User::withTrashed()->whereIn('id', [...$pages->pluck('created_by'), ...array_filter(array_map(fn ($c) => $c->done_by, array_merge(...array_values($news ?: [[]]))))])->pluck('name', 'id')->all();
        $on = [];
        foreach ($items ?? RivalBook::items($u, $companyId, $competitorId)['rows'] as $r) {
            $at = $r['price'] === null ? null : PageAddress::of($r['price']['url']);
            if ($at instanceof PageAddress && $r['state'] === 'shown') $on[$at->key][] = ['id' => $r['id'], 'rival_id' => $r['rival_id'], 'name' => $r['name'], 'price' => RivalBook::money($r['price']['money']), 'seen_on' => $r['price']['seen_on']];
        }
        $late = self::late($pages->all());
        $rows = [];
        foreach ($pages as $p) {
            $mine = $news[$p->id] ?? [];
            // أسعارُ صاحب الصفحة وحدَه، إن كانت لمنافس
            $prices = array_values(array_filter($on[$p->url_key] ?? [], fn ($i) => $p->competitor_id === null || $i['rival_id'] === $p->competitor_id));
            $rows[] = ['id' => $p->id, 'name' => $p->name, 'url' => $p->url, 'site' => WebHost::human((string) WebHost::of($p->url)), 'words' => $p->words, 'every' => $p->every, 'facts' => (bool) $p->facts, 'within' => (int) $p->within, 'on' => $p->state === 'on', 'rival_id' => $p->competitor_id, 'rival' => $p->competitor_id === null ? null : RivalBook::name($u, $rivals[$p->competitor_id]),
                'by' => $people[$p->created_by] ?? 'حسابٌ حُذف', 'state' => $p->last, 'said' => self::said($p, $mine[0] ?? null, $late[$p->id] ?? null), 'miss' => $p->state === 'on' && $p->last !== null && $p->last !== 'read', 'read_on' => $p->read_at?->toDateString(), 'title' => $p->title, 'landed' => $p->landed, 'lines' => count(PageLines::unpack($p->prints)),
                'waiting' => (int) ($open[$p->id] ?? 0), 'items' => $prices, 'hidden' => ! $sees,
                'news' => array_map(fn (WatchedPageChange $c) => ['id' => $c->id, 'kind' => $c->kind, 'said' => PageWatch::say($c), 'seen_on' => $c->seen_at->toDateString(), 'added' => $sees ? $c->added ?? [] : [], 'was' => $sees ? $c->was ?? [] : [], 'more' => max(0, $c->added_count - count($c->added ?? [])), 'done' => $c->done_at === null ? null : ($people[$c->done_by] ?? 'حسابٌ حُذف') . ' في ' . $c->done_at->toDateString()], $mine)];
        }
        usort($rows, fn ($a, $b) => [$b['on'], $b['waiting'] > 0, $b['miss']] <=> [$a['on'], $a['waiting'] > 0, $a['miss']]);

        return $rows;
    }

    /**
     * الصفحاتُ التي تغيّرت ولم يُقرأ خبرُها، الأحدثُ أولاً. أخبارُ الصفحة معاً، و`earlier` ما سبقها ولا يُعرض
     *
     * @param  list<array<string, mixed>>  $pages
     * @return list<array<string, mixed>>
     */
    public static function waiting(array $pages): array
    {
        $out = [];
        foreach ($pages as $p) {
            $news = array_values(array_filter($p['news'], fn ($c) => $c['done'] === null));
            if ($news !== []) $out[] = ['news' => $news, 'earlier' => $p['waiting'] - count($news)] + $p;
        }
        usort($out, fn ($a, $b) => $b['news'][0]['id'] <=> $a['news'][0]['id']);

        return $out;
    }

    /** أرأى أحدٌ سعراً معروضاً في هذه الصفحة؟ */
    public static function pricedOn(WatchedPage $p): bool
    {
        foreach (CompetitorPrice::query()->where('company_id', $p->company_id)->whereNull('withdrawn_at')->distinct()->orderBy('url')->limit(5000)->pluck('url') as $url) {
            $at = PageAddress::of((string) $url);
            if ($at instanceof PageAddress && $at->key === $p->url_key) return true;
        }

        return false;
    }

    /** حالُ الصفحة في جملة. ما تعذّر لا يُقال فيه «كما هي» */
    private static function said(WatchedPage $p, ?WatchedPageChange $last, ?string $late): string
    {
        $read = $p->read_at?->toDateString();

        return match (true) {
            $p->state !== 'on' => 'متوقفة' . ($read ? '. آخرُ قراءةٍ في ' . $read : ''),
            $p->last === null => 'لم تُقرأ بعد',
            $p->last !== 'read' => PageLook::STATES[$p->last] . ($p->tried_at ? ' (' . $p->tried_at->toDateString() . ')' : '') . ($read ? '. آخرُ ما قرأناه منها في ' . $read : ''),
            $late !== null => ($last !== null ? 'تغيّرت في ' . $last->seen_at->toDateString() . '. آخرُ قراءةٍ في ' : 'آخرُ قراءةٍ في ') . $read . $late,
            $last !== null => 'تغيّرت في ' . $last->seen_at->toDateString() . '. قُرئت في ' . $read,
            $p->words !== null && $p->prints === '' => 'لا نجد فيها ما يهمّك. قُرئت في ' . $read,
            default => 'كما هي منذ ' . $p->created_at?->toDateString() . '. قُرئت في ' . $read,
        };
    }

    /**
     * ما فات موعدُها ولم تُقرأ ولم يتعذّر فيها شيء: لا يُسكت عنها، ويُقال السببُ إن كان من عندنا.
     *
     * @param  array<array-key, WatchedPage>  $pages
     * @return array<string, string>
     */
    private static function late(array $pages): array
    {
        $late = array_filter($pages, static fn (WatchedPage $p) => $p->state === 'on' && $p->last === 'read' && $p->read_at?->lt(now()->subDays($p->every === 'week' ? 8 : 2)));
        if ($late === []) return [];
        $stopped = ReadingStop::on();
        $closed = $stopped ? [] : Sites::closedAmong(array_values(array_map(static fn (WatchedPage $p) => Sites::of($p->url), $late)));
        $out = [];
        foreach ($late as $p) $out[$p->id] = '. ولم تُقرأ بعدها' . match (true) {
            $stopped => ': ' . Manners::OURS[Manners::STOPPED],
            isset($closed[Sites::of($p->url)]) => ': ' . Manners::OURS[Manners::CLOSED],
            default => ' مع أن موعدَها فات',
        };

        return $out;
    }

    /** آخرُ أخبار كلِّ صفحة، باستعلامٍ واحد @param list<string> $ids @return array<string, list<WatchedPageChange>> */
    private static function news(array $ids): array
    {
        $ranked = DB::table('watched_page_changes')->whereIn('page_id', $ids)->selectRaw('id, row_number() over (partition by page_id order by id desc) as n');
        $out = [];
        foreach (WatchedPageChange::query()->whereIn('id', DB::query()->fromSub($ranked, 'r')->where('n', '<=', self::NEWS)->select('id'))->orderByDesc('id')->get() as $c) $out[$c->page_id][] = $c;

        return $out;
    }
}
