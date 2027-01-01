<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Company;
use App\Models\Strategy\WatchedPage;
use App\Models\Strategy\WatchedPageChange;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use App\Support\Platform\WebHost;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Watching/{WatchVisits,Rhythm,HowItStands}.php
 *
 * النظرُ إلى الصفحات في مواعيدها. أوّلُ نظرةٍ تتعلّم ولا تُخبر. وكلُّ تغيُّرٍ صفٌّ واحدٌ وتنبيهٌ واحد. وما تعذّر لا
 * يُكتب تغيُّراً ولا يُقال «كما هي»: يبقى آخرُ ما قُرئ بيومه. والاختفاءُ يُقال بعد مرتين متتاليتين ومرةً واحدة.
 */
final class PageWatch
{
    /** بعدها يُقال إن الصفحةَ لا تُقرأ */
    private const GIVES_UP = 3;

    private const SHOWN = 8;

    /** بين نظرتين يطلبهما إنسان، بالدقائق */
    private const REST = 5;

    /** أكثرُ من هذا من موقعٍ واحدٍ في دورةٍ واحدة إزعاج */
    private const A_SITE = 5;

    /** أقصى ما تنظر إليه الشركةُ في اليوم، مجدولاً كان أو بيد إنسان */
    public static function daily(): int
    {
        return max(1, min(500, (int) setting('strategy.watch_daily', 60)));
    }

    /** ما نُظر إليه اليوم في الشركة */
    public static function used(string $companyId): int
    {
        return (int) WatchedPage::query()->where('company_id', $companyId)->whereDate('looks_on', today())->sum('looks');
    }

    /**
     * دورةٌ واحدة: ما حان موعدُه، الأقدمُ أولاً
     *
     * @return array{looked: int, changed: int, missed: int, broken: int}
     */
    public static function run(int $most = 60, int $seconds = 240): array
    {
        $told = ['looked' => 0, 'changed' => 0, 'missed' => 0, 'broken' => 0];
        if (self::shut() || ReadingStop::on()) return $told;
        $until = microtime(true) + $seconds;
        $q = WatchedPage::query()->where('state', 'on')->where('next_at', '<=', now())->orderBy('next_at')->orderBy('id');
        $sites = [];
        foreach ($q->whereIn('company_id', CompanyFeatures::onlyEnabled(SectionAccess::MARKET))->limit(2000)->pluck('url', 'id') as $id => $url) {
            if ($told['looked'] >= $most || microtime(true) > $until) break;
            $site = (string) WebHost::of($url);
            if (($sites[$site] ?? 0) >= self::A_SITE) continue;
            try {
                $came = self::look((string) $id, deep: true);
            } catch (\Throwable $e) {
                $told['broken']++;
                report($e);
                continue;
            }
            if (! in_array($came, ['first', 'same', 'changed', 'missed'], true)) continue;
            $sites[$site] = ($sites[$site] ?? 0) + 1;
            $told['looked']++;
            if ($came === 'changed' || $came === 'missed') $told[$came]++;
        }

        return $told;
    }

    /**
     * نظرةٌ واحدة. تُحجز الصفحةُ أولاً ثم تُقرأ خارج المعاملة ثم يُكتب ما كان
     *
     * @return string 'first' · 'same' · 'changed' · 'missed' · 'held' · 'busy' · 'early' · 'off' · 'shut'، أو سببٌ من `Manners::OURS`
     */
    public static function look(string $id, bool $asked = false, bool $deep = false): string
    {
        $p = self::shut() ? 'shut' : self::claim($id, $asked);
        if (is_string($p)) return $p;

        $look = PageLook::at($p[0]->url, $p[0]->words, $p[0]->company_id);
        $came = self::keep($p[0], $look, $p[1]);
        // صفحاتُ الموقع الأخرى في الجولة وحدَها: لا ينتظرها إنسانٌ أمام صفحة
        if ($deep && $p[0]->facts && in_array($came, ['first', 'same', 'changed'], true)) PageFinds::inside($p[0], $look);

        return $came;
    }

    /** @return array{0: WatchedPage, 1: ?Carbon}|'held'|'busy'|'early'|'off' الصفحةُ، ومتى جُرّبت قبل هذه المرّة */
    private static function claim(string $id, bool $asked): array|string
    {
        $company = WatchedPage::query()->whereKey($id)->value('company_id');

        return DB::transaction(function () use ($id, $asked, $company) {
            // الشركةُ قبل الصفحة: عددُ اليوم يُحسب والبابُ مغلق
            Company::query()->whereKey($company)->lockForUpdate()->value('id');
            $p = self::locked($id);
            if ($p->state !== 'on' || ! CompanyFeatures::on(SectionAccess::MARKET, $p->company_id)) return 'off';
            if ($p->busy_until?->isFuture()) return 'busy';
            if ($asked ? $p->tried_at?->gt(now()->subMinutes(self::REST)) : $p->next_at === null || $p->next_at->isFuture()) return 'early';
            if (self::used($p->company_id) >= self::daily()) {
                // بلغت الشركةُ حدَّها: ما حان موعدُه ينتظر الغد، وليس هذا إخفاقاً
                if ($p->next_at !== null && ! $p->next_at->isFuture()) $p->update(['next_at' => today()->addDay()->addMinutes(5)]);

                return 'held';
            }
            $before = $p->tried_at;
            $p->update(['busy_until' => now()->addMinutes(3), 'tried_at' => now(), 'looks' => $p->looks_on?->isToday() ? $p->looks + 1 : 1, 'looks_on' => today()->toDateString()]);

            return [$p, $before];
        });
    }

    private static function keep(WatchedPage $asked, PageLook $look, ?Carbon $before): string
    {
        return DB::transaction(function () use ($asked, $look, $before) {
            $p = self::locked($asked->id);
            // أُوقفت أو غُيّر ما يهمّ وهي تُقرأ: ما جاء جوابٌ عن سؤالٍ لم يعد قائماً
            if ($p->state !== 'on' || $p->words !== $asked->words || $p->url !== $asked->url) {
                $p->update(['busy_until' => null]);

                return 'off';
            }
            // لم نطلبها لسببٍ من عندنا: لا نظرةَ تُحسب ولا إخفاقَ على الصفحة، وتعود بعد حين
            if ($look->state === 'held') {
                $due = $p->next_at !== null && ! $p->next_at->isFuture();
                $p->update(['busy_until' => null, 'tried_at' => $before, 'looks' => max(0, $p->looks - 1)] + ($due ? ['next_at' => match ($look->why) {
                    Manners::FULL => today()->addDay()->addMinutes(5), Manners::CLOSED => now()->addDay(), default => now()->addHour()}] : []));

                return (string) $look->why;
            }

            return $look->state === 'read' ? self::read($p, $look) : self::missed($p, $look);
        });
    }

    /** @return 'first'|'same'|'changed' */
    private static function read(WatchedPage $p, PageLook $look): string
    {
        $first = $p->prints === null;
        $had = PageLines::unpack($p->prints);
        $back = self::wasTold($p, 'gone');
        $new = $first ? [] : array_diff_key($look->lines, array_flip($had));
        $left = $first ? [] : array_values(array_diff($had, array_map('strval', array_keys($look->lines))));
        $changed = $new !== [] || $left !== [] || $back;
        $since = $p->read_at;
        $led = $p->landed;
        $was = array_values(array_filter(array_map(fn ($k) => in_array($k[0], $left, true) ? $k[1] : null, $p->kept ?? [])));
        $kept = [];
        foreach ($p->words === null ? [] : array_slice($look->lines, 0, self::SHOWN, true) as $print => $line) $kept[] = [(string) $print, $line];
        $p->update(['busy_until' => null, 'last' => 'read', 'read_at' => now(), 'misses' => 0, 'in_a_row' => $changed ? $p->in_a_row + 1 : 0, 'title' => $look->title, 'landed' => $look->landed,
            'prints' => PageLines::pack(array_map('strval', array_keys($look->lines))), 'kept' => $p->words === null ? null : $kept, 'next_at' => self::next($p)]);
        AlertEngine::settle(self::unreadKey($p));
        if ($p->facts) PageFinds::keep($p, $look, $p->url, [$p->url, $led]);
        if (! $changed) return $first ? 'first' : 'same';

        self::tell($p, WatchedPageChange::query()->create(['page_id' => $p->id, 'company_id' => $p->company_id, 'kind' => $back ? 'back' : 'text', 'seen_at' => now(), 'since' => $since,
            'added' => array_slice(array_values($new), 0, self::SHOWN), 'added_count' => count($new), 'was' => $was, 'gone_count' => count($left)]));

        return 'changed';
    }

    /** @return 'changed'|'missed' */
    private static function missed(WatchedPage $p, PageLook $look): string
    {
        // قالها الموقعُ مرتين متتاليتين لصفحةٍ قرأناها من قبل: اختفت. ومرةٌ واحدة قد تكون عطلاً عندهم
        $gone = $look->state === 'gone' && $p->last === 'gone' && $p->read_at !== null && ! self::wasTold($p, 'gone');
        $misses = $p->misses + 1;
        $led = $p->landed;
        $wait = in_array($look->state, PageLook::SETTLED, true) || ($look->state === 'gone' && $p->last === 'gone') ? 168 : ($look->state === 'gone' ? 24 : min(168, 6 * 2 ** min(5, $misses - 1)));
        $p->update(['busy_until' => null, 'last' => $look->state, 'landed' => $look->landed ?? $p->landed, 'misses' => min(60000, $misses), 'next_at' => now()->addHours($wait)]);
        if ($look->state === 'elsewhere') PageFinds::gone($p, $led);
        if ($gone) {
            PageFinds::gone($p, $led);
            AlertEngine::settle(self::unreadKey($p));
            self::tell($p, WatchedPageChange::query()->create(['page_id' => $p->id, 'company_id' => $p->company_id, 'kind' => 'gone', 'seen_at' => now(), 'since' => $p->read_at, 'gone_count' => count(PageLines::unpack($p->prints))]));

            return 'changed';
        }
        if ($misses >= self::GIVES_UP && ! self::wasTold($p, 'gone')) {
            AlertEngine::raise(self::unreadKey($p), ['title' => "تعذّرت قراءةُ صفحة «{$p->name}»", 'body' => PageLook::STATES[$look->state] . '. حاولنا ' . Counted::of($misses, 'look') . ($p->read_at ? '، وآخرُ ما قرأناه في ' . $p->read_at->toDateString() : '، ولم نقرأها قط') . '.', 'severity' => 'low', 'reopen_after_min' => 7 * 1440] + self::about($p));
        }

        return 'missed';
    }

    /** كلُّ تغيُّرٍ تنبيهٌ واحد، وتنبيهُ التغيُّر قبله يُغلق: الصفحةُ تعرض ما لم يُقرأ كلَّه */
    private static function tell(WatchedPage $p, WatchedPageChange $c): void
    {
        self::hush($p, 'market:page:%');
        $waiting = WatchedPageChange::query()->where('page_id', $p->id)->whereNull('done_at')->count();
        AlertEngine::raise(self::key($c), ['title' => ['text' => 'تغيّرت', 'gone' => 'اختفت', 'back' => 'عادت'][$c->kind] . " صفحة «{$p->name}»",
            'body' => self::say($c) . ($waiting > 1 ? ' ولها ' . Counted::of($waiting, 'change') . ' لم يُقرأ بعد.' : '') . ($p->in_a_row >= 3 && $p->words === null ? ' تتغيّر في كلِّ نظرة: اكتب ما يهمّك فيها لتصلك أخبارُه وحدَه.' : ''),
            'severity' => $p->words !== null || PageBook::pricedOn($p) ? 'medium' : 'low'] + self::about($p));
    }

    /** الاتصالُ بالخارج مطفأٌ في هذه البيئة كلِّها: لا يُحسب على الصفحات إخفاقاً */
    private static function shut(): bool
    {
        return (string) config('hub.outbound', 'on') === 'off';
    }

    /** ما يُقال لمن طلب النظرة */
    public static function answer(string $came, WatchedPage $p): string
    {
        if (Manners::ours($came)) return 'لم نطلب الصفحة: ' . Manners::OURS[$came] . '.';

        return match ($came) {
            'first' => $p->words !== null && $p->prints === '' ? 'قُرئت الصفحة، ولا نجد فيها ما يهمّك الآن. نخبرك حين يظهر.' : 'قُرئت الصفحة. نخبرك حين يتغيّر شيءٌ فيها.',
            'same' => 'لا جديد في الصفحة منذ آخر قراءة.',
            'changed' => 'تغيّر شيءٌ في الصفحة. تجده أعلى القائمة.',
            'held' => 'بلغت الشركةُ حدَّها اليوم (' . Counted::of(self::daily(), 'look') . '). تُقرأ غداً.',
            'busy' => 'تُقرأ الصفحةُ الآن. أعد فتح القائمة بعد دقيقة.',
            'early' => 'نظرنا إليها قبل قليل. انتظر ' . Counted::of(self::REST, 'minute') . '.',
            'off' => 'مراقبةُ الصفحة متوقفة.',
            'shut' => 'الاتصالُ بالخارج مطفأٌ في هذه البيئة، فلا تُقرأ صفحةٌ منها.',
            default => 'لم تُقرأ الصفحة: ' . (PageLook::STATES[$p->last] ?? 'سببٌ غير معروف') . '.' . ($p->landed !== null && $p->last === 'elsewhere' ? ' إن كان العنوانُ الجديد لها فاكتبه.' : ''),
        };
    }

    /** ما تغيّر بالعدد، بلا كلمةٍ من الصفحة: ما كتبه غريبٌ لا يدخل إشعاراً */
    public static function say(WatchedPageChange $c): string
    {
        $since = $c->since === null ? '' : ' آخرُ قراءةٍ قبلها في ' . $c->since->toDateString() . '.';
        if ($c->kind === 'gone') return 'الموقعُ يقول إنها غيرُ موجودة.' . $since;
        $parts = array_filter([$c->added_count ? 'جدّ فيها ' . Counted::of($c->added_count, 'line') : null, $c->gone_count ? 'ذهب منها ' . Counted::of($c->gone_count, 'line') : null]);

        return ($parts === [] ? 'عادت الصفحةُ تُقرأ' : implode('، و', $parts)) . '.' . $since;
    }

    public static function key(WatchedPageChange $c): string
    {
        return MarketWatch::DOMAIN . ":page:{$c->id}";
    }

    public static function link(WatchedPage $p): string
    {
        return route('market.pages', ['company' => $p->company_id], false) . '#p-' . $p->id;
    }

    /** يُغلق ما فُتح من تنبيهات الصفحة */
    public static function hush(WatchedPage $p, string $like = 'market:%'): void
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', MarketWatch::DOMAIN)->where('subject', $p->id)->where('dedup_key', 'like', $like)->where('status', '!=', 'resolved')->orderBy('id')->pluck('dedup_key');
        foreach ($open as $key) AlertEngine::settle((string) $key);
    }

    private static function unreadKey(WatchedPage $p): string
    {
        return MarketWatch::DOMAIN . ":unread:{$p->id}";
    }

    /** أكان آخرُ ما قيل عنها كذا؟ */
    private static function wasTold(WatchedPage $p, string $kind): bool
    {
        return $p->read_at !== null && $p->news()->value('kind') === $kind;
    }

    private static function next(WatchedPage $p): Carbon
    {
        return Carbon::now()->addDays($p->every === 'week' ? 7 : 1);
    }

    private static function locked(string $id): WatchedPage
    {
        $q = WatchedPage::query()->whereKey($id);
        $q->lockForUpdate();

        return $q->firstOrFail();
    }

    /** @return array<string, mixed> */
    private static function about(WatchedPage $p): array
    {
        return ['module' => 'competitors', 'record_id' => $p->competitor_id, 'company_id' => $p->company_id, 'domain' => MarketWatch::DOMAIN, 'subject' => $p->id, 'link' => self::link($p), 'recipients' => [$p->created_by], 'fields' => $p->competitor_id === null ? [] : ['name']];
    }
}
