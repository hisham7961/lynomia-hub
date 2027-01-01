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
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * **ما استُخرج من الصفحات المراقَبة** حيث طلب إنسانٌ ذلك (C-051، E-028): نصُّ كلِّ صفحةٍ بنسخه، وما أعلنته عن
 * الأسعار بياناً بجانب سطورها، كلٌّ حرفاً وموضعُه مكتوبٌ عليه. ولا سعرَ منها جاهزٌ للقبول: يكتبه إنسانٌ قرأه.
 * الصفحةُ بياناتٌ لا تعليمات: لا نموذجَ يقرؤها، ولا يدخل منها شيءٌ سجلَّ المنافسين ولا الأسواق من نفسه.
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
        $why = (SchemaCache::hasColumn('page_versions', 'unsure_why') ? ['unsure_why' => $got['why']] : []) + (self::isStatedKept() ? ['stated' => $got['stated'], 'left_at' => null] : []);
        $print = hash('sha256', $text);
        $last = PageVersion::query()->where('page_id', $p->id)->where('url_key', $at->key)->tap(static fn ($q) => $q->orderByDesc('id'))->first();
        if ($last !== null && $last->print === $print) $last->update(['last_read_at' => now(), 'title' => $look->title, 'unsure' => $got['unsure']] + $why);
        else PageVersion::query()->create(['page_id' => $p->id, 'company_id' => $p->company_id, 'url' => $at->url, 'url_key' => $at->key, 'title' => $look->title, 'print' => $print, 'text' => $text, 'cut' => mb_strlen($all) > self::TEXT, 'unsure' => $got['unsure'], 'first_read_at' => now(), 'last_read_at' => now()] + $why);
        $old = PageVersion::query()->where('page_id', $p->id)->where('url_key', $at->key)->orderByDesc('id')->skip(self::KEEP_VERSIONS)->take(100)->pluck('id');
        if ($old->isNotEmpty()) PageVersion::query()->whereIn('id', $old)->delete();
        self::drop($p, array_diff(self::keys([$url, ...$led]), [$at->key]));
    }

    /** اختفت الصفحةُ نفسُها: لا يُكتب سعرٌ مما كانت تقوله */
    public static function gone(WatchedPage $p, ?string $led = null): void
    {
        self::drop($p, self::keys([$p->url, $p->landed, $led]));
    }

    /** لم تعد هذه العناوينُ تُقرأ: لا تُعرض أسعارُها ولا يُكتب منها، ويبقى نصُّها بيومه @param array<string> $keys */
    private static function drop(WatchedPage $p, array $keys, bool $but = false): void
    {
        if (! self::ready() || ! self::isStatedKept() || ($keys === [] && ! $but)) return;
        $q = PageVersion::query()->where('page_id', $p->id)->whereNull('left_at');
        ($but ? $q->whereNotIn('url_key', $keys) : $q->whereIn('url_key', $keys))->update(['left_at' => now()]);
    }

    private static function isStatedKept(): bool
    {
        return SchemaCache::hasColumn('page_versions', 'stated');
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
     * @return array<string, array{versions: list<array<string, mixed>>, unsure: int}>
     */
    public static function of(User $u, array $pageIds): array
    {
        if ($pageIds === [] || ! self::ready() || ! RivalBook::seesPrices($u)) return [];
        $out = [];
        // نسختان لكلِّ عنوان تكفيان لما تغيّر: يُقرأ نصُّهما لا نصُّ كلِّ ما حُفظ
        $ranked = DB::table('page_versions')->whereIn('page_id', $pageIds)->selectRaw('id, row_number() over (partition by page_id, url_key order by id desc) as n');
        /** @var array<string, array<string, list<PageVersion>>> $of */
        $of = [];
        foreach (PageVersion::query()->whereIn('id', DB::query()->fromSub($ranked, 'r')->where('n', '<=', 2)->select('id'))->orderByDesc('id')->get() as $v) $of[$v->page_id][$v->url_key][] = $v;
        foreach ($of as $page => $urls) {
            $out[$page] = ['versions' => [], 'unsure' => 0];
            foreach ($urls as $vs) {
                $lines = PageLines::of($vs[0]->text);
                $was = isset($vs[1]) ? PageLines::of($vs[1]->text) : null;
                $left = $vs[0]->left_at !== null;
                $shown = $left ? [] : self::shown($vs[0]);
                $stated = $left ? [] : self::stated($vs[0]);
                if (! $left) $out[$page]['unsure'] += $vs[0]->unsure;
                $out[$page]['versions'][] = ['lines' => $shown, 'stated' => array_column($stated, 'text'), 'apart' => ($apart = self::apart($stated, $shown))['differ'], 'notes' => $apart['notes'], 'seen' => self::seen($vs[0]), 'why' => $left ? [] : array_intersect_key(StatedPrice::WHY, $vs[0]->unsure_why ?? []), 'left' => $vs[0]->left_at?->toDateString(),
                    'priced' => $left ? 0 : $vs[0]->unsure, 'id' => $vs[0]->id, 'url' => $vs[0]->url, 'title' => $vs[0]->title, 'read_on' => $vs[0]->last_read_at->toDateString(), 'since' => $vs[0]->first_read_at->toDateString(), 'cut' => $vs[0]->cut,
                    'added' => $was === null ? [] : array_slice(array_values(array_diff_key($lines, $was)), 0, 8), 'gone' => $was === null ? [] : array_slice(array_values(array_diff_key($was, $lines)), 0, 8), 'before' => isset($vs[1]) ? $vs[1]->last_read_at->toDateString() : null];
            }
        }

        return $out;
    }

    /** سطورُ الأسعار كما تُعرض @return array<int, array{line: string, before: list<string>, after: list<string>}> */
    private static function shown(PageVersion $v): array
    {
        return array_slice(PriceLines::lines($v->text), 0, self::LINES, true);
    }

    /** @return list<array{text: string, numbers: list<string>, currencies?: list<string>}> */
    private static function stated(PageVersion $v): array
    {
        return self::isStatedKept() ? array_values($v->stated ?? []) : [];
    }

    /**
     * أيختلف ما في البيانات عمّا في النصّ، رقماً أو عملة؟ وما سكت عنه أحدُهما لا يخالف. وعملةٌ لا يسمّيها النصُّ بيقين تُقال ولا تُعدّ خلافاً.
     *
     * @param  list<array{text: string, numbers: list<string>, currencies?: list<string>}>  $stated
     * @param  array<int, array{line: string, before: list<string>, after: list<string>}>  $shown
     * @return array{differ: int, notes: list<string>} `differ` كم رقماً تقوله الصفحةُ إن اختلفت أرقامُها، وكم عملةً إن اختلفت عملاتُها
     */
    private static function apart(array $stated, array $shown): array
    {
        $data = PriceLines::numbers(array_merge(...array_column($stated, 'numbers')));
        $text = PriceLines::priced(array_column($shown, 'line'));
        $new = array_filter($text, static fn (array $n) => ! PriceLines::isAmong($n, $data));
        $only = array_filter($data, static fn (array $n) => ! PriceLines::isAmong($n, $text));
        $numbers = $data === [] || $text === [] || ($new === [] && $only === []) ? 0 : count($data) + count($new);

        $said = PriceLines::currencies(implode("\n", array_merge(...array_column($stated, 'currencies'))))['codes'];
        $seen = PriceLines::currenciesOf($shown);
        $all = array_unique([...$said, ...$seen['codes']]);
        $coins = $said === [] || $seen['codes'] === [] || (count($all) === count($said) && count($all) === count($seen['codes'])) ? 0 : count($all);

        $says = array_filter([$numbers === 0 ? null : ($numbers === 2 ? 'رقمين مختلفين' : 'أرقاماً مختلفة'), $coins === 0 ? null : ($coins === 2 ? 'عملتين مختلفتين' : 'عملاتٍ مختلفة')]);

        return ['differ' => $numbers + $coins, 'notes' => array_values(array_filter([$says === [] ? null : 'الصفحة تقول ' . implode(' و', $says), $seen['is_vague'] ? 'نصُّ الصفحة لا يسمّي عملتَه بوضوح' : null]))];
    }

    /** بصمةُ ما عُرض من بياناتها: تتغيّر ونصُّ الصفحة كما هو */
    private static function seen(PageVersion $v): string
    {
        return hash('sha256', implode("\n", array_column(self::stated($v), 'text')));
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
     * يقرأ إنسانٌ بياناً أو سطراً من الصفحة ويكتب السعرَ بنفسه. يُحفظ أنه كتبه، ومعه ما قرأه حرفاً ورابطُه ويومُ قراءته.
     * وما كتبه وليس في شيءٍ مما عُرض عليه يُسأل عنه، ثم يُقبل إن أكّده هو نفسَه.
     *
     * @param  array<string, mixed>  $in  `version` و`seen` و`line` (مكانُ السطر في نصِّ النسخة، أو `d0` لأوّل بيان) و`item` أو `name`، و`amount` و`currency` و`for`، و`unit` لوحدةٍ منه، و`confirm` المبلغُ الذي أُكّد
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
            self::refuse($v->left_at !== null, 'لم نعد نقرأ هذه الصفحة، فلا يُكتب سعرٌ مما كانت تقوله.', 'line');
            self::refuse(! hash_equals(self::seen($v), (string) $in['seen']), 'تغيّرت بياناتُ الصفحة بعد أن فتحتها. اقرأها الآن ثم اكتب.', 'line');
            [$shown, $stated] = [self::shown($v), self::stated($v)];
            $at = (string) $in['line'];
            $isData = str_starts_with($at, 'd');
            $said = $isData ? (isset($stated[(int) substr($at, 1)]) ? ['line' => $stated[(int) substr($at, 1)]['text'], 'before' => [], 'after' => []] : null) : $shown[(int) $at] ?? null;
            if ($said === null) throw self::no('اختر ما قرأته: بياناً من بيانات الصفحة أو سطراً من نصِّها.', 'line');
            $exact = static fn (mixed $n): string => filled($n) ? (string) BigDecimal::of((string) $n)->toScale(6) : '';
            $isThere = PriceLines::isAmong([$exact($in['amount'])], PriceLines::numbers([...array_merge(...array_column($stated, 'numbers')), ...array_column($shown, 'line')]));
            self::refuse(! $isThere && $exact($in['confirm'] ?? null) !== $exact($in['amount']), "المبلغ {$in['amount']} ليس في بيان الصفحة ولا في ما عُرض من نصِّها. صحّحه، أو أكّد أنه السعر.", 'confirm');
            self::refuse(strlen($v->url) > 500, 'رابطُ الصفحة أطولُ مما يُحفظ مع السعر. سجّله بيدك في صفحة المنافس.', 'line');
            $unit = $in['for'] === 'unit' ? trim((string) ($in['unit'] ?? '')) : null;
            self::refuse($unit === '', 'اكتب الوحدة، مثل كيلو أو متر.', 'unit');
            $i = self::item($u, $p, $in, $v->url, $unit === null ? (string) $in['for'] : 'once', $unit);
            $price = RivalDesk::price($u, $i, ['amount' => $in['amount'], 'currency' => $in['currency'], 'kind' => 'list', 'tax' => 'unknown', 'seen_on' => $v->last_read_at->toDateString(), 'price_url' => $v->url, 'note' => hub_fit(($isThere ? 'كتبه قارئٌ من ' : 'كتبه قارئٌ وأكّده، وليس في الصفحة كما قُرئت. ما اختاره من ') . ($isData ? 'بيان الصفحة: ' : 'نصّ الصفحة: ') . $said['line'], 500)]);
            PageFact::query()->updateOrCreate(['page_id' => $p->id, 'fact_key' => hash('sha256', "typed|{$price->id}")], ['company_id' => $p->company_id, 'kind' => 'typed', 'name' => $i->name, 'amount' => $price->amount, 'currency' => $price->currency,
                'passage' => hub_fit(implode("\n", [...$said['before'], $said['line'], ...$said['after']]), 600), 'url' => $v->url, 'url_key' => $v->url_key, 'first_read_at' => $v->first_read_at, 'read_at' => $v->last_read_at, 'state' => 'accepted', 'decided_by' => $u->id, 'decided_at' => now(), 'became' => "competitor_prices:{$price->id}"]);
            hub_audit(self::AUDIT_ACTION, 'competitors', null, hub_fit('كتابةُ سعرٍ قُرئ في صفحة: ' . $p->name, 300), ['company_id' => $p->company_id, 'after' => ['page' => $p->id, 'version' => $v->id, 'line' => $at, 'is_there' => $isThere, 'price' => $price->id]]);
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
