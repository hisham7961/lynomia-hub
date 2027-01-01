<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\Market;
use App\Models\Strategy\PageFact;
use App\Models\Strategy\PageVersion;
use App\Models\Strategy\WatchedPage;
use App\Models\User;
use App\Support\Ai\Sources\SiteReader;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\SchemaCache;
use App\Support\Research\Extraction\PriceLines;
use App\Support\Research\Extraction\StatedPrice;
use Illuminate\Support\Facades\DB;

/**
 * **ما استُخرج من الصفحات المراقَبة** حيث طلب إنسانٌ ذلك (C-051، E-028): نصُّ كلِّ صفحةٍ بنسخه، والسعرُ الذي أعلنته بياناً جاهزاً
 * للقبول، وسطورُ الأسعار في كلامها حرفاً بما حولها يكتب منها إنسانٌ السعرَ بنفسه.
 * الصفحةُ بياناتٌ لا تعليمات: لا نموذجَ يقرؤها، ولا يدخل منها شيءٌ سجلَّ المنافسين ولا الأسواق حتى يقبله إنسانٌ رآه.
 */
final class PageFinds
{
    use Refuses;

    public const AUDIT_ACTION = 'ما استُخرج من الصفحات';

    public const WITHIN = 5;

    private const TEXT = 60000;

    private const KEEP_VERSIONS = 12;

    /** كم سطرَ سعرٍ يُعرض من صفحةٍ واحدة. والباقي في نصِّها */
    public const LINES = 30;

    /** علامةُ صنفٍ سعرُه لوحدةٍ منه، في حقل حجمه */
    private const EACH = 'لكل ';

    /** لأيِّ شيءٍ السعرُ الذي يكتبه إنسان */
    public const FOR = ['once' => 'للشيء كلِّه، مرّةً واحدة', 'month' => 'لشهر', 'quarter' => 'لثلاثة أشهر', 'year' => 'لسنة', 'unit' => 'لوحدةٍ منه، ككيلو أو متر'];

    /** ما يغلب أن فيه سعر: يُقرأ قبل غيره من صفحات الموقع */
    private const LIKELY = '~pric|plan|package|product|shop|store|offer|menu|سعر|أسعار|اسعار|باق|منتج|متجر|عرض|عروض~iu';

    public static function ready(): bool
    {
        return SchemaCache::hasTable('page_facts') && SchemaCache::hasTable('page_versions') && SchemaCache::hasColumn('watched_pages', 'facts');
    }

    /**
     * يحفظ ما قرأته نظرةٌ واحدة. يُنادى والصفحةُ مقفلة.
     *
     * @param  list<?string>  $led  عناوينُ كانت الصفحةُ عليها: إن انتهت اليومَ إلى غيرها فما قالته هناك لا تقوله الآن
     */
    public static function keep(WatchedPage $p, PageLook $look, string $url, array $led = []): void
    {
        if ($look->html === null || ! self::ready()) return;
        $at = PageAddress::of($look->landed ?? $url);
        if (! $at instanceof PageAddress) return;
        $all = PriceLines::text($look->html);
        $text = mb_substr($all, 0, self::TEXT);
        $got = PriceLines::in($look->html, $text);
        $why = SchemaCache::hasColumn('page_versions', 'unsure_why') ? ['unsure_why' => $got['why']] : [];
        $print = hash('sha256', $text);
        $last = PageVersion::query()->where('page_id', $p->id)->where('url_key', $at->key)->tap(static fn ($q) => $q->orderByDesc('id'))->first();
        if ($last !== null && $last->print === $print) $last->update(['last_read_at' => now(), 'title' => $look->title, 'unsure' => $got['unsure']] + $why);
        else PageVersion::query()->create(['page_id' => $p->id, 'company_id' => $p->company_id, 'url' => $at->url, 'url_key' => $at->key, 'title' => $look->title, 'print' => $print, 'text' => $text, 'cut' => mb_strlen($all) > self::TEXT, 'unsure' => $got['unsure'], 'first_read_at' => now(), 'last_read_at' => now()] + $why);
        $old = PageVersion::query()->where('page_id', $p->id)->where('url_key', $at->key)->orderByDesc('id')->skip(self::KEEP_VERSIONS)->take(100)->pluck('id');
        if ($old->isNotEmpty()) PageVersion::query()->whereIn('id', $old)->delete();

        $had = PageFact::query()->where('page_id', $p->id)->where('kind', 'price')->where('url_key', $at->key)->get()->keyBy('fact_key');
        $now = [];
        foreach ($got['prices'] as $f) {
            $key = hash('sha256', implode('|', ['price', $at->key, hub_ar_norm($f['name']), $f['amount'], $f['currency'] ?? '', hub_ar_norm($f['passage'])]));
            $now[$key] = true;
            $was = $had[$key] ?? null;
            // ما رُدّ يبقى مردوداً، وما قُبل مقبولاً: يتقدّم يومُ قراءته وحدَه. وما اختفى ثم عاد يُقترح من جديد
            if ($was !== null) $was->update(['read_at' => now()] + ($was->state === 'gone' ? ['state' => 'waiting'] : []));
            else PageFact::query()->create($f + ['page_id' => $p->id, 'company_id' => $p->company_id, 'kind' => 'price', 'fact_key' => $key, 'url' => $at->url, 'url_key' => $at->key, 'first_read_at' => now(), 'read_at' => now(), 'state' => 'waiting']);
        }
        foreach ($had as $key => $f) if (! isset($now[$key]) && $f->state === 'waiting') $f->update(['state' => 'gone']);
        self::drop($p, array_diff(self::keys([$url, ...$led]), [$at->key]));
    }

    /** اختفت الصفحةُ نفسُها: ما لم يُحسم من أسعارها لا يُقبل */
    public static function gone(WatchedPage $p, ?string $led = null): void
    {
        self::drop($p, self::keys([$p->url, $p->landed, $led]));
    }

    /** ما لم يُحسم من أسعار هذه العناوين لا يُقبل @param array<string> $keys */
    private static function drop(WatchedPage $p, array $keys, bool $but = false): void
    {
        if (! self::ready() || ($keys === [] && ! $but)) return;
        $q = PageFact::query()->where('page_id', $p->id)->where('kind', 'price')->where('state', 'waiting');
        ($but ? $q->whereNotIn('url_key', $keys) : $q->whereIn('url_key', $keys))->update(['state' => 'gone', 'updated_at' => now()]);
    }

    /** @param list<?string> $urls @return list<string> */
    private static function keys(array $urls): array
    {
        $out = [];
        foreach ($urls as $u) if ($u !== null && ($at = PageAddress::of($u)) instanceof PageAddress) $out[] = $at->key;

        return array_values(array_unique($out));
    }

    /** صفحاتٌ أخرى من الموقع نفسِه، بما طلب صاحبُ الصفحة، في الجولة المجدولة وحدَها. كلُّ طلبٍ يمرّ بآداب `Door` وحدوده */
    public static function inside(WatchedPage $p, PageLook $look): void
    {
        if ($look->html === null || ! self::ready()) return;
        $own = PageAddress::of($p->url);
        $links = [];
        foreach (SiteReader::parse($look->html, $look->landed ?? $p->url)['links'] as $l) {
            $at = PageAddress::of($l);
            if ($at instanceof PageAddress && $own instanceof PageAddress && $at->key !== $own->key) $links[$at->key] ??= $at->url;
        }
        $links = array_values($links);
        usort($links, static fn ($a, $b) => preg_match(self::LIKELY, rawurldecode($b)) <=> preg_match(self::LIKELY, rawurldecode($a)));
        $links = array_slice($links, 0, max(0, min(self::WITHIN, $p->within)));
        // ما لم نعد نقرؤه من صفحات الموقع لا يبقى سعرُه القديمُ معروضاً. وما تعذّر اليومَ يبقى بيومه
        self::drop($p, self::keys([$p->url, $look->landed, ...$links]), but: true);
        foreach ($links as $url) {
            $in = PageLook::at($url, null, $p->company_id, false);
            if ($in->state === 'held') return;
            DB::transaction(static function () use ($p, $in, $url): void {
                $now = WatchedPage::query()->whereKey($p->id)->tap(static fn ($q) => $q->lockForUpdate())->first();
                if ($now === null || $now->state !== 'on' || ! $now->facts || $now->url !== $p->url) return;
                if ($in->state === 'read') self::keep($now, $in, $url);
                // قالها الموقعُ: ليست موجودة. وما تعذّر لا يُقال فيه شيء
                elseif (in_array($in->state, ['gone', 'elsewhere'], true)) self::drop($p, self::keys([$url]));
            });
        }
    }

    /**
     * ما استُخرج من صفحاتٍ يراها هذا القارئ. ومن حُجبت عنه أسعارُ المنافسين لا يصله منها شيء، ولا عددُها.
     *
     * @param  list<string>  $pageIds  من `PageBook::pages` لهذا القارئ
     * @return array<string, array{waiting: list<array<string, mixed>>, versions: list<array<string, mixed>>, unsure: int, why: array<string, int>, refused: int}>
     */
    public static function of(User $u, array $pageIds): array
    {
        if ($pageIds === [] || ! self::ready() || ! RivalBook::seesPrices($u)) return [];
        $out = [];
        foreach (PageFact::query()->where('kind', 'price')->tap(static fn ($q) => $q->whereIn('page_id', $pageIds)->whereIn('state', ['waiting', 'refused'])->orderBy('url')->orderBy('name')->orderBy('amount')->orderBy('id')->limit(2000))->get() as $f) {
            $out[$f->page_id] ??= self::NONE;
            if ($f->state === 'refused') $out[$f->page_id]['refused']++;
            else $out[$f->page_id]['waiting'][] = ['id' => $f->id, 'name' => $f->name, 'amount' => self::plain((string) $f->amount), 'currency' => $f->currency, 'money' => $f->currency === null ? self::plain((string) $f->amount) . ' (العملةُ غير مؤكدة)' : RivalBook::money(\App\Support\Money\Money::of((string) $f->amount, $f->currency)),
                'passage' => $f->passage, 'url' => $f->url, 'read_on' => $f->read_at?->toDateString(), 'seen' => self::seen($f)];
        }
        // نسختان لكلِّ عنوان تكفيان لما تغيّر: يُقرأ نصُّهما لا نصُّ كلِّ ما حُفظ
        $ranked = DB::table('page_versions')->whereIn('page_id', $pageIds)->selectRaw('id, row_number() over (partition by page_id, url_key order by id desc) as n');
        $of = [];
        foreach (PageVersion::query()->whereIn('id', DB::query()->fromSub($ranked, 'r')->where('n', '<=', 2)->select('id'))->orderByDesc('id')->get() as $v) $of[$v->page_id][$v->url_key][] = $v;
        foreach ($of as $page => $urls) {
            $out[$page] ??= self::NONE;
            foreach ($urls as $vs) {
                $lines = PageLines::of($vs[0]->text);
                $was = isset($vs[1]) ? PageLines::of($vs[1]->text) : null;
                $out[$page]['unsure'] += $vs[0]->unsure;
                foreach ($vs[0]->unsure_why ?? [] as $k => $n) if (isset(StatedPrice::WHY[$k])) $out[$page]['why'][$k] = ($out[$page]['why'][$k] ?? 0) + (int) $n;
                $out[$page]['versions'][] = ['lines' => array_slice(PriceLines::lines($vs[0]->text), 0, self::LINES, true), 'priced' => $vs[0]->unsure, 'id' => $vs[0]->id, 'url' => $vs[0]->url, 'title' => $vs[0]->title, 'read_on' => $vs[0]->last_read_at->toDateString(), 'since' => $vs[0]->first_read_at->toDateString(), 'cut' => $vs[0]->cut,
                    'added' => $was === null ? [] : array_slice(array_values(array_diff_key($lines, $was)), 0, 8), 'gone' => $was === null ? [] : array_slice(array_values(array_diff_key($was, $lines)), 0, 8), 'before' => isset($vs[1]) ? $vs[1]->last_read_at->toDateString() : null];
            }
        }

        return $out;
    }

    private const NONE = ['waiting' => [], 'versions' => [], 'unsure' => 0, 'why' => [], 'refused' => 0];

    private static function plain(string $n): string
    {
        return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
    }

    /** بصمةُ ما عُرض: ما قُبل هو ما رآه من قبله */
    private static function seen(PageFact $f): string
    {
        return hash('sha256', implode('|', [$f->fact_key, $f->state, (string) $f->read_at?->toDateString()]));
    }

    /**
     * يقبل إنسانٌ سعراً: يُكتب في سجلِّ المنافس بيوم قراءته ورابطه. لصنفٍ يختاره، أو صنفٍ جديدٍ بالاسم الذي يكتبه.
     *
     * @param  array{item?: ?string, name?: ?string, seen: string}  $in
     */
    public static function accept(User $u, WatchedPage $p, string $id, array $in): void
    {
        self::one($u, $p, $id, $in['seen'], static function (PageFact $f, WatchedPage $p) use ($u, $in): array {
            self::refuse($p->competitor_id === null, 'هذه الصفحةُ ليست لمنافس. اختر منافسَها أولاً ثم اقبل السعر.', 'fact');
            self::refuse(strlen($f->url) > 500, 'رابطُ الصفحة أطولُ مما يُحفظ مع السعر. سجّله بيدك في صفحة المنافس.', 'fact');
            self::refuse(! in_array($f->currency, RivalDesk::CURRENCIES, true), 'لم تقل الصفحةُ العملةَ بيقين. سجّل السعرَ بيدك في صفحة المنافس.', 'fact');
            $price = ['amount' => (string) $f->amount, 'currency' => $f->currency, 'kind' => 'list', 'tax' => 'unknown', 'seen_on' => $f->read_at?->toDateString(), 'price_url' => $f->url, 'note' => hub_fit('من الصفحة: ' . $f->passage, 500)];
            $i = self::item($u, $p, $in, $f->url, 'once', null);

            return ['accepted', 'competitor_prices:' . RivalDesk::price($u, $i, $price)->id, null];
        });
    }

    /** الصنفُ الذي يُكتب عليه السعر: مسجّلٌ سعرُه للشيء نفسِه، أو جديدٌ @param array<string, mixed> $in */
    private static function item(User $u, WatchedPage $p, array $in, string $url, string $period, ?string $unit): CompetitorItem
    {
        $size = $unit === null ? null : self::EACH . $unit;
        if (blank($in['item'] ?? null)) {
            self::refuse(blank($in['name'] ?? null), 'اختر صنفاً مسجّلاً، أو اكتب اسمَ الصنف الجديد.', 'item');

            return RivalDesk::add($u, $p->company_id, (string) $p->competitor_id, ['name' => $in['name'], 'url' => $url, 'period' => $period, 'size' => $size]);
        }
        $i = RivalDesk::item($u, (string) $in['item']);
        self::refuse($i->company_id !== $p->company_id || $i->competitor_id !== $p->competitor_id, 'اختر صنفاً من أصناف هذا المنافس.', 'item');
        $each = str_starts_with((string) $i->size, self::EACH) ? (string) $i->size : null;
        self::refuse($i->period !== $period || hub_ar_norm((string) $each) !== hub_ar_norm((string) $size), 'سعرُ هذا الصنف في السجلّ: ' . ($each ?? PriceBeside::PERIODS[$i->period]) . '، وهذا السعرُ لغير ذلك. أضفه صنفاً جديداً.', 'item');

        return $i;
    }

    /**
     * يقرأ إنسانٌ سطراً من الصفحة ويكتب السعرَ بنفسه. يُحفظ أنه كتبه، ومعه السطرُ حرفاً ورابطُه ويومُ قراءته.
     *
     * @param  array<string, mixed>  $in  `version` و`line` (مكانُه في نصِّ النسخة) و`item` أو `name`، و`amount` و`currency` و`for`، و`unit` لوحدةٍ منه
     */
    public static function write(User $u, WatchedPage $p, array $in): void
    {
        self::mayWrite($u, $p);
        abort_unless(RivalBook::seesPrices($u), 404);
        abort_unless(RivalDesk::writesPrices($u), 403, 'أسعارُ المنافسين محجوبةٌ عن دورك أو للقراءة فقط');
        DB::transaction(static function () use ($u, $p, $in): void {
            $p = WatchedPage::query()->whereKey($p->id)->tap(static fn ($q) => $q->lockForUpdate())->firstOrFail();
            self::refuse(! $p->facts, 'أُوقف استخراجُ الأسعار من هذه الصفحة. أعِده ثم اكتب ما فيها.', 'line');
            self::refuse($p->competitor_id === null, 'هذه الصفحةُ ليست لمنافس. اختر منافسَها أولاً ثم اكتب السعر.', 'line');
            $v = PageVersion::query()->where('page_id', $p->id)->findOrFail($in['version']);
            self::refuse(PageVersion::query()->where('page_id', $p->id)->where('url_key', $v->url_key)->where('id', '>', $v->id)->exists(), 'تغيّرت الصفحةُ بعد أن فتحتها. اقرأ سطورَها الآن ثم اكتب.', 'line');
            $said = PriceLines::lines($v->text)[(int) $in['line']] ?? null;
            if ($said === null) throw self::no('اختر سطراً من سطور الصفحة.', 'line');
            self::refuse(strlen($v->url) > 500, 'رابطُ الصفحة أطولُ مما يُحفظ مع السعر. سجّله بيدك في صفحة المنافس.', 'line');
            $unit = $in['for'] === 'unit' ? trim((string) ($in['unit'] ?? '')) : null;
            self::refuse($unit === '', 'اكتب الوحدة، مثل كيلو أو متر.', 'unit');
            $i = self::item($u, $p, $in, $v->url, $unit === null ? (string) $in['for'] : 'once', $unit);
            $price = RivalDesk::price($u, $i, ['amount' => $in['amount'], 'currency' => $in['currency'], 'kind' => 'list', 'tax' => 'unknown', 'seen_on' => $v->last_read_at->toDateString(), 'price_url' => $v->url, 'note' => hub_fit('كتبه قارئٌ من سطر الصفحة: ' . $said['line'], 500)]);
            PageFact::query()->updateOrCreate(['page_id' => $p->id, 'fact_key' => hash('sha256', "typed|{$price->id}")], ['company_id' => $p->company_id, 'kind' => 'typed', 'name' => $i->name, 'amount' => $price->amount, 'currency' => $price->currency,
                'passage' => hub_fit(implode("\n", [...$said['before'], $said['line'], ...$said['after']]), 600), 'url' => $v->url, 'url_key' => $v->url_key, 'first_read_at' => $v->first_read_at, 'read_at' => $v->last_read_at, 'state' => 'accepted', 'decided_by' => $u->id, 'decided_at' => now(), 'became' => "competitor_prices:{$price->id}"]);
            hub_audit(self::AUDIT_ACTION, 'competitors', null, hub_fit('كتابةُ سعرٍ من سطر صفحة: ' . $p->name, 300), ['company_id' => $p->company_id, 'after' => ['page' => $p->id, 'version' => $v->id, 'line' => (int) $in['line'], 'price' => $price->id]]);
        });
    }

    public static function refuseOne(User $u, WatchedPage $p, string $id, string $seen, string $why): void
    {
        abort_unless(RivalDesk::writesPrices($u), 403, 'أسعارُ المنافسين محجوبةٌ عن دورك أو للقراءة فقط');
        self::one($u, $p, $id, $seen, static fn (): array => ['refused', null, $why]);
    }

    /** @param \Closure(PageFact, WatchedPage): array{0: 'accepted'|'refused', 1: ?string, 2: ?string} $do */
    private static function one(User $u, WatchedPage $p, string $id, string $seen, \Closure $do): void
    {
        self::mayWrite($u, $p);
        abort_unless(RivalBook::seesPrices($u), 404);
        DB::transaction(static function () use ($u, $p, $id, $seen, $do): void {
            $p = WatchedPage::query()->whereKey($p->id)->tap(static fn ($q) => $q->lockForUpdate())->firstOrFail();
            $f = PageFact::query()->where('page_id', $p->id)->where('kind', 'price')->whereKey($id)->tap(static fn ($q) => $q->lockForUpdate())->firstOrFail();
            self::refuse(! $p->facts, 'أُوقف استخراجُ الأسعار من هذه الصفحة. أعِده ثم اقبل ما فيها.', 'fact');
            self::refuse($f->state !== 'waiting' || ! hash_equals(self::seen($f), $seen), 'تغيّرت الصفحةُ أو حُسم هذا السعرُ بعد أن فتحت القائمة. اقرأه كما هو الآن.', 'fact');
            [$state, $became, $why] = $do($f, $p);
            $f->update(['state' => $state, 'became' => $became, 'why' => $why, 'decided_by' => $u->id, 'decided_at' => now()]);
            // المبلغُ لا يُكتب في التدقيق: يقرؤه من حُجب عنه السعر
            hub_audit(self::AUDIT_ACTION, 'competitors', null, hub_fit(($state === 'accepted' ? 'قبول سعرٍ من صفحة: ' : 'ردُّ سعرٍ من صفحة: ') . $p->name, 300), ['company_id' => $p->company_id, 'after' => ['page' => $p->id, 'fact' => $f->id, 'state' => $state]]);
        });
    }

    /**
     * يقتبس إنسانٌ من الصفحة جواباً عن سؤالٍ من أسئلة سوق: كلامٌ في الصفحة حرفاً بحرف، وإن كُتب رقمٌ فهو فيه.
     *
     * @param  array<string, mixed>  $in  `version` و`passage` و`market` و`question`، وما يطلبه السؤالُ من رقم
     */
    public static function quote(User $u, WatchedPage $p, array $in): Market
    {
        self::mayWrite($u, $p);
        abort_unless(RivalBook::seesPrices($u), 404);
        $m = Market::query()->where('company_id', $p->company_id)->find($in['market']);
        abort_if($m === null, 404);

        return DB::transaction(static function () use ($u, $p, $m, $in): Market {
            $v = PageVersion::query()->where('page_id', $p->id)->findOrFail($in['version']);
            $newer = PageVersion::query()->where('page_id', $p->id)->where('url_key', $v->url_key)->where('id', '>', $v->id)->exists();
            self::refuse($newer, 'تغيّرت الصفحةُ بعد أن فتحتها. اقرأ نصَّها الآن ثم اقتبس.', 'passage');
            $said = trim((string) preg_replace('/\s+/u', ' ', (string) $in['passage']));
            self::refuse(mb_strlen($said) < 8 || ! PriceLines::says($v->text, $said), 'هذا الكلامُ ليس في الصفحة كما قرأناها. انسخه منها كما هو، بلا تعديل.', 'passage');
            foreach (['number', 'number_to'] as $n) self::refuse(filled($in[$n] ?? null) && ! PriceLines::names($said, (string) $in[$n]), 'الرقمُ ليس في الكلام المقتبس.', $n);
            $site = \App\Support\Platform\WebHost::human((string) \App\Support\Platform\WebHost::of($v->url));
            $f = EntryDesk::fact($u, $m, ['kind' => 'source', 'body' => $said, 'source' => hub_fit($site . ($v->title ? '، ' . $v->title : ''), 200), 'url' => strlen($v->url) > 500 ? null : $v->url, 'seen_on' => $v->last_read_at->toDateString()] + array_intersect_key($in, array_flip(['question', 'number', 'number_to', 'currency', 'counts', 'year'])));
            PageFact::query()->updateOrCreate(['page_id' => $p->id, 'fact_key' => hash('sha256', "answer|{$f->id}")], ['company_id' => $p->company_id, 'kind' => 'answer', 'passage' => $said, 'url' => $v->url, 'url_key' => $v->url_key, 'first_read_at' => $v->first_read_at, 'read_at' => $v->last_read_at, 'state' => 'accepted', 'decided_by' => $u->id, 'decided_at' => now(), 'became' => "market_facts:{$f->id}"]);

            return $m;
        });
    }

    /** نصُّ الصفحة كما قُرئ، لمن يقتبس منه */
    public static function text(User $u, WatchedPage $p, string $version): PageVersion
    {
        abort_unless(PageBook::sees($u, $p) && RivalBook::seesPrices($u) && self::ready(), 404);

        return PageVersion::query()->where('page_id', $p->id)->findOrFail(strlen($version) > 18 ? 0 : (int) $version);
    }

    /** أصنافُ المنافس التي يُضاف إليها السعر @return array<string, string> */
    public static function items(string $companyId): array
    {
        return CompetitorItem::query()->where('company_id', $companyId)->where('state', '!=', 'dropped')->orderBy('name')->orderBy('id')->limit(1000)->get(['id', 'name', 'size', 'competitor_id'])
            ->groupBy('competitor_id')->map(static fn ($g) => $g->mapWithKeys(static fn ($i) => [$i->id => $i->name . ($i->size ? "، {$i->size}" : '')])->all())->all();
    }

    private static function mayWrite(User $u, WatchedPage $p): void
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $p->company_id);
        abort_unless(PageBook::sees($u, $p), 404);
    }
}
