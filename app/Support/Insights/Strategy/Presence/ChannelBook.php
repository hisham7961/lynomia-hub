<?php

namespace App\Support\Insights\Strategy\Presence;

use App\Models\User;
use App\Support\Platform\Counted;
use App\Support\Platform\WebHost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Presence/Channels/ChannelNumbers.php
 *
 * حساباتُ الشركة على المنصات وعلاماتُها، من سجلاتها. لا تُقرأ منصةٌ من هنا: العددُ بيومه الذي سُجِّل فيه، والسكونُ
 * يُقال عمّا سُجِّل عندنا لا عمّا نُشر هناك.
 */
final class ChannelBook
{
    /** حسابٌ نشطٌ لم يُسجَّل له منشورٌ منذ هذا يُقال إنه ساكن */
    private const QUIET_DAYS = 30;

    /** يوماً يُنظر فيها إلى سلسلة المتابعين */
    private const LOOK_BACK = 120;

    /** مصادرُ تقيس. وغيرُها يدٌ كتبت، ولقطةُ كلِّ يومٍ تنسخ ما كتبته */
    private const MEASURED = ['n8n', 'api', 'webhook'];

    /** @return ?list<array<string, mixed>> null = لا يقرأ وحدةَ السوشال */
    public static function accounts(User $u, string $companyId): ?array
    {
        $q = SeenRows::in($u, 'social', $companyId);
        if ($q === null) return null;
        $all = SeenRows::get($u, 'social', $q->orderBy('platform')->orderBy('handle'), ['platform', 'handle', 'url', 'status', 'followers']);
        $ids = $all->pluck('id')->map('strval')->all();
        $counts = SeenRows::sees($u, 'social', 'followers');
        $points = $counts ? hub_metric_bulk_series('social', $ids, ['followers'], self::LOOK_BACK) : [];
        $posts = self::posts($u, $ids);
        $status = SeenRows::sees($u, 'social', 'status');
        $rows = [];
        foreach ($all as $a) {
            $p = $posts[$a->id] ?? null;
            $last = $p === null ? null : Carbon::parse($p->last_at);
            $active = blank($a->status) || $a->status === 'نشط';
            $f = $counts ? self::followers($points[$a->id]['followers'] ?? [], $a->followers) : null;
            $rows[] = ['id' => (string) $a->id, 'name' => trim($a->platform . ' ' . $a->handle) ?: 'حساب', 'url' => filled($a->url) && ($to = hub_safe_url($a->url)) !== '#' ? $to : null, 'status' => $a->status, 'active' => $active, 'followers' => $f, 'said' => $counts ? self::followed($f) : null,
                'post_on' => $last?->toDateString(), 'post_said' => $posts === null ? null : ($last === null ? 'لا منشورَ مسجلاً له فيما تقرؤه.' : 'آخرُ منشورٍ في ' . $last->toDateString() . ($p->n > 0 ? '، و' . Counted::of((int) $p->n, 'post') . ' في ثلاثين يوماً' : '') . '.'),
                'quiet' => $status && $active && $last !== null && $last->lt(now()->subDays(self::QUIET_DAYS))];
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $sites مواقعُ الشركة من `PresenceBook::sites` @return ?list<array<string, mixed>> */
    public static function brands(User $u, string $companyId, array $sites): ?array
    {
        $q = SeenRows::in($u, 'brands', $companyId);
        if ($q === null) return null;
        $all = SeenRows::get($u, 'brands', $q->orderBy('name'), ['name', 'website', 'tmStatus', 'tmExpiry', 'status']);
        $tm = SeenRows::sees($u, 'brands', 'tmStatus');
        $hosts = $all->mapWithKeys(fn ($b) => [(string) $b->id => WebHost::site($b->website)])->filter()->all();
        // من كلِّ السجلات لا مما يراه القارئُ وحدَه: «بلا سجلّ» لا تُقال لما له سجلٌّ في شركةٍ أخرى
        $known = $hosts === [] ? [] : DB::table('websites')->whereNull('deleted_at')->whereIn('site_host', array_values($hosts))->distinct()->pluck('site_host')->flip()->all();
        $mine = array_column($sites, 'id', 'site');
        $rows = [];
        foreach ($all as $b) {
            $host = $hosts[(string) $b->id] ?? null;
            $until = $b->tm_expiry === null ? null : Carbon::parse($b->tm_expiry);
            $past = $until !== null && $until->lt(today());
            $live = $b->status !== 'متوقفة';
            $rows[] = ['id' => (string) $b->id, 'name' => $b->name === null ? 'علامة' : (string) $b->name, 'status' => $b->status, 'host' => $host === null ? null : WebHost::shown($host), 'site_id' => $host === null ? null : ($mine[$host] ?? null),
                // صفحةٌ على Instagram أو متجرٌ في سوقٍ ليست موقعاً نملك نطاقَه
                'loose' => $live && $host !== null && ! str_contains($host, '/') && ! isset($known[$host]),
                'tm_near' => $live && $until !== null && $until->lte(today()->addDays(PresenceBook::SOON_DAYS)), 'tm_past' => $past,
                'tm' => ! $tm && $until === null ? null : 'التسجيل: ' . (filled($b->tm_status) ? $b->tm_status : ($tm ? 'حالُه غيرُ مكتوب' : 'حالُه محجوبٌ عن دورك')) . ($until === null ? '' : ($past ? '، وانتهى في ' : '، ويُجدَّد قبل ') . $until->toDateString()) . '.'];
        }

        return $rows;
    }

    // ── داخليّ ──

    /** آخرُ منشورٍ مسجَّلٍ لكلِّ حساب وكم نُشر في ثلاثين يوماً، أو null لمن لا يقرؤها @param list<string> $ids @return ?array<string, object> */
    private static function posts(User $u, array $ids): ?array
    {
        $q = SeenRows::sees($u, 'posts', 'status', 'pubAt', 'socialId') ? hub_read('posts', $u) : null;

        return $q?->whereIn('social_id', $ids)->where('status', 'منشور')->whereNotNull('pub_at')->where('pub_at', '<=', now())
            ->selectRaw('social_id, max(pub_at) as last_at, sum(case when pub_at >= ? then 1 else 0 end) as n', [now()->subDays(self::QUIET_DAYS)->format('Y-m-d H:i:s')])->groupBy('social_id')->get()->keyBy('social_id')->all();
    }

    /**
     * عددُ المتابعين بيومه. ما كُتب باليد يُنسخ كلَّ يومٍ في السلسلة، فيومُه يومُ تغيّر لا يومُ نُسخ
     *
     * @param  list<array{at: Carbon, value: float, source: string}>  $points  الأقدمُ أولاً
     * @return array{n: int, on: ?string, exact: bool, was: ?int, was_on: ?string}|null null = لا رقم
     */
    private static function followers(array $points, mixed $typed): ?array
    {
        if ($points === []) return filled($typed) ? ['n' => (int) $typed, 'on' => null, 'exact' => false, 'was' => null, 'was_on' => null] : null;
        $i = array_key_last($points);
        $last = $points[$i];
        $measured = in_array($last['source'], self::MEASURED, true);
        while (! $measured && $i > 0 && $points[$i - 1]['value'] === $last['value']) $i--;
        $on = $points[$i]['at'];
        // قبل شهرٍ من يومه، أو أقدمُ ما نعرفه
        $before = array_values(array_filter($points, fn ($p) => $p['at']->lte($on->copy()->subDays(self::QUIET_DAYS))));
        $was = $before !== [] ? $before[count($before) - 1] : ($i > 0 ? $points[0] : null);

        // أوّلُ ما في السلسلة: قد يكون كُتب قبلها، فيُقال «لم يتغيّر منذ»
        return ['n' => (int) $last['value'], 'on' => $on->toDateString(), 'exact' => $measured || $i > 0, 'was' => $was === null ? null : (int) $was['value'], 'was_on' => $was === null ? null : $was['at']->toDateString()];
    }

    /** @param array{n: int, on: ?string, exact: bool, was: ?int, was_on: ?string}|null $f */
    private static function followed(?array $f): string
    {
        if ($f === null) return 'لا رقمَ لمتابعيه.';
        $said = 'المتابعون ' . number_format($f['n']) . ($f['exact'] ? " في {$f['on']}" : ($f['on'] === null ? '، ولا نعرف متى كُتب' : "، ولم يتغيّر الرقمُ منذ {$f['on']}"));

        return $said . ($f['was'] === null || $f['was'] === $f['n'] ? '' : '، وكانوا ' . number_format($f['was']) . " في {$f['was_on']}") . '.';
    }
}
