<?php

namespace App\Support\Research\Rules;

use App\Support\Platform\SchemaCache;
use App\Support\Platform\WebHost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * **كلُّ موقعٍ خارجَنا:** أيُقرأ، وكم بين طلبين، ومتى يُترك. بين الطلبين أطولُ ثلاث: ما كتبناه، وما كتبه المالكُ لهذا الموقع، وما طلبه
 * هو في `robots.txt`. وموقعٌ تعثّر مراراً يستريح ساعةً تطول. والدورُ يُؤخذ من القاعدة فلا يأخذه عاملان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Rules/{Pace,HostRules}.php
 */
final class Sites
{
    public const TABLE = 'outside_hosts';

    /** أقصى ما يُنتظر الدورُ في الطلب نفسِه. وما بعُد يُترك لوقتٍ آخر */
    public const PATIENCE = 10;

    /** أطولُ ما نأخذه من `Crawl-delay`: موقعٌ يطلب يوماً بين طلبين لا تُقرأ صفحاتُه الخمسُ في أسبوع */
    private const MOST_ASKED = 1800;

    private const ENOUGH = 5;

    private const REST_MINUTES = 30;

    private const LONGEST_REST = 1440;

    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    public static function gap(): int
    {
        return max(1, min(60, (int) setting('research.seconds_between', 3)));
    }

    /** الموقعُ بصورةٍ واحدة: بلا `www` */
    public static function of(string $url): string
    {
        return mb_substr(WebHost::of($url) ?? strtolower((string) parse_url($url, PHP_URL_HOST)), 0, 190);
    }

    /** أغلقه المالك، هو أو نطاقاً فوقه؟ */
    public static function closed(string $site): bool
    {
        if (! self::ready()) return false;

        return DB::table(self::TABLE)->whereIn('host', self::andAbove($site))->where('standing', 'closed')->exists();
    }

    /** أأذن به المالكُ بالاسم؟ وما أُغلق نطاقٌ فوقه ليس مأذوناً */
    public static function allowed(string $site): bool
    {
        return self::ready() && ! self::closed($site) && DB::table(self::TABLE)->where('host', $site)->where('standing', 'allowed')->exists();
    }

    /** @return list<string> */
    private static function andAbove(string $site): array
    {
        $all = [$site];
        for ($rest = $site; ($dot = strpos($rest, '.')) !== false;) {
            $rest = substr($rest, $dot + 1);
            if (str_contains($rest, '.')) $all[] = $rest;
        }

        return $all;
    }

    /** يستريح بعد أن تعثّر مراراً أو طلب أن نبتعد؟ @param bool $asked ما طلبه هو وحدَه */
    public static function rests(string $site, bool $asked = false): bool
    {
        if (! self::ready() || ($asked && ! self::keepsAsked())) return false;

        return DB::table(self::TABLE)->where('host', $site)->where($asked ? 'asked_until' : 'rests_until', '>', now())->exists();
    }

    private static function keepsAsked(): bool
    {
        return SchemaCache::hasColumn(self::TABLE, 'asked_until');
    }

    /** ما أغلقه المالكُ من هذه المواقع، باستعلامٍ واحد @param list<string> $sites @return array<string, true> */
    public static function closedAmong(array $sites): array
    {
        if ($sites === [] || ! self::ready()) return [];
        $closed = DB::table(self::TABLE)->where('standing', 'closed')->whereIn('host', array_values(array_unique(array_merge(...array_map(self::andAbove(...), $sites)))))->pluck('host', 'host')->all();

        return array_fill_keys(array_filter($sites, static fn (string $s) => array_intersect_key(array_flip(self::andAbove($s)), $closed) !== []), true);
    }

    /** يأخذ الدورَ وينتظره إن قرُب. `false` = الدورُ بعيد، ولم يُؤخذ */
    public static function turn(string $site): bool
    {
        if (! self::ready()) return true;
        self::known($site);
        $wait = DB::transaction(static function () use ($site): ?int {
            $s = DB::table(self::TABLE)->where('host', $site)->lockForUpdate()->first(['next_at', 'gap_seconds', 'robots_seconds']);
            $next = Carbon::parse($s->next_at ?? now());
            $wait = max(0, (int) ceil(now()->diffInSeconds($next)));
            if ($wait > self::PATIENCE) return null;
            DB::table(self::TABLE)->where('host', $site)->update(['next_at' => now()->addSeconds($wait + max(self::gap(), (int) $s?->gap_seconds, min(self::MOST_ASKED, (int) $s?->robots_seconds))), 'updated_at' => now()]);

            return $wait;
        });
        if ($wait === null) return false;
        if ($wait > 0) Sleep::for($wait)->seconds();

        return true;
    }

    /** أجاب، ولو بـ«غير موجودة»: الموقعُ قائم */
    public static function wentWell(string $site): void
    {
        if (self::ready()) DB::table(self::TABLE)->where('host', $site)->update(['failures' => 0, 'rests_until' => null, 'read_at' => now(), 'updated_at' => now()] + (self::keepsAsked() ? ['asked_until' => null] : []));
    }

    /** لم يُجب أو طلب أن نبتعد @param ?int $asked ثوانٍ طلبها الموقعُ نفسُه (`Retry-After`) */
    public static function wentWrong(string $site, ?int $asked = null): void
    {
        if (! self::ready()) return;
        DB::transaction(static function () use ($site, $asked): void {
            $failures = min(1000, 1 + (int) DB::table(self::TABLE)->where('host', $site)->lockForUpdate()->value('failures'));
            $rest = max($failures < self::ENOUGH ? 0 : min(self::LONGEST_REST, self::REST_MINUTES * 2 ** min(6, $failures - self::ENOUGH)), (int) ceil(min(self::LONGEST_REST * 60, (int) $asked) / 60));
            DB::table(self::TABLE)->where('host', $site)->update(['failures' => $failures, 'rests_until' => $rest === 0 ? null : now()->addMinutes($rest), 'updated_at' => now()] + (self::keepsAsked() ? ['asked_until' => (int) $asked > 0 ? now()->addSeconds(min(self::LONGEST_REST * 60, (int) $asked)) : null] : []));
        });
    }

    /** ما طلبه الموقعُ بين طلبين (`Crawl-delay`)، أو لا شيء */
    public static function robotsSaid(string $site, ?int $seconds): void
    {
        if (! self::ready()) return;
        self::known($site);
        DB::table(self::TABLE)->where('host', $site)->update(['robots_seconds' => $seconds, 'updated_at' => now()]);
    }

    public static function known(string $site): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['id' => (string) Str::uuid(), 'host' => $site, 'standing' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    }
}
