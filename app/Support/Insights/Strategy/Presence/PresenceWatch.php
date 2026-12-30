<?php

namespace App\Support\Insights\Strategy\Presence;

use App\Models\AlertRule;
use App\Models\Project;
use App\Models\Strategy\PresenceCheck;
use App\Models\Website;
use App\Support\Assets\SiteHosts;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Presence/Findings.php
 *
 * يقرأ ما كتبه المراقبُ ولا يطلب صفحة. كلُّ انقطاعٍ صفٌّ واحدٌ ببدايته ونهايته، وتنبيهٌ واحد. وما لم يُفحص لا يفتح
 * شيئاً ولا يُغلقه: انقطاعُ الفحص ليس جواباً.
 */
final class PresenceWatch
{
    public const DOMAIN = 'presence';

    /** @return array{sites: int, opened: int, closed: int, broken: int} */
    public static function run(): array
    {
        SiteHosts::fill();
        $on = CompanyFeatures::onlyEnabled(SectionAccess::PRESENCE);
        $q = Website::query();
        $q->whereIn('company_id', $on)->orderBy('id');
        $sites = $q->get()->keyBy('id');
        $reads = SiteReading::many($sites->filter(fn (Website $w) => (bool) $w->monitor_on)->keys()->map('strval')->all());
        $together = self::allAtOnce($reads);
        $q = PresenceCheck::query();
        $q->whereNull('over_at')->orderBy('id');
        $open = $q->get()->groupBy('record_id');
        $told = ['sites' => count($reads), 'opened' => 0, 'closed' => 0, 'broken' => 0];
        // حُذف الموقعُ أو نُقل إلى شركةٍ أخرى أو أُطفئت قدرتُه: ما وُجد فيه لا يُتابَع
        $mine = fn (PresenceCheck $c) => ($sites[$c->record_id] ?? null)?->company_id === $c->company_id;
        foreach ($open->flatten()->reject($mine) as $c) $told['closed'] += self::over($c, 'off');
        foreach ($sites as $id => $w) {
            try {
                [$opened, $closed] = self::site($w, $reads[$id] ?? null, ($open[$id] ?? collect())->filter($mine)->keyBy('kind'), $together);
                $told['opened'] += $opened;
                $told['closed'] += $closed;
            } catch (\Throwable $e) {
                $told['broken']++;
                report($e);
            }
        }

        return $told;
    }

    /** ما يُقال عن موقعٍ الآن: لا يُجيب، أو شهادتُه تنتهي. تقرؤه الشاشةُ أيضاً فلا تخالف التنبيه @return array<'down'|'cert', ?string> الصنفُ ⇒ سببُه */
    public static function issues(object $w, ?SiteReading $r): array
    {
        if ($r === null || ! self::meantToWork($w)) return [];
        $out = [];
        if ($r->state((bool) $w->monitor_on) === 'down') $out['down'] = $r->why;
        // توقّف لأن شهادتَه انتهت: خبرٌ واحدٌ لا خبران
        if ($r->certNear() && ($out['down'] ?? null) !== 'cert') $out['cert'] = null;

        return $out;
    }

    /** موقعٌ «قيد التطوير» أو «متوقف» لا يُنتظر منه جواب */
    public static function meantToWork(object $w): bool
    {
        return blank($w->status) || $w->status === 'يعمل';
    }

    /**
     * @param  \Illuminate\Support\Collection<array-key, PresenceCheck>  $open  المفتوحُ لهذا الموقع بصنفه
     * @return array{0: int, 1: int} كم فُتح وكم أُغلق
     */
    private static function site(Website $w, ?SiteReading $r, \Illuminate\Support\Collection $open, bool $together): array
    {
        $now = self::issues($w, $r);
        $opened = $closed = 0;
        foreach (['down', 'cert'] as $kind) {
            $had = $open[$kind] ?? null;
            if (array_key_exists($kind, $now)) {
                if ($had === null) $opened += self::open($w, $r, $kind, $now[$kind], $together);
                else self::still($had, $w, $r);
            } elseif ($had !== null && ($end = self::ending($w, $r, $kind)) !== null) $closed += self::over($had, $end);
        }

        return [$opened, $closed];
    }

    /** أانتهى ما كان مفتوحاً؟ null = لا نعرف بعد */
    private static function ending(Website $w, ?SiteReading $r, string $kind): ?string
    {
        if ($r === null || ! self::meantToWork($w)) return 'unwatched';
        if ($kind === 'down') return $r->up && $r->ups >= SiteReading::UP_AFTER ? 'fixed' : null;

        // وهو متوقفٌ لأجلها تبقى مفتوحة
        return $r->certTo !== null && ! $r->certNear() ? 'fixed' : null;
    }

    private static function open(Website $w, SiteReading $r, string $kind, ?string $why, bool $together): int
    {
        $row = ['company_id' => $w->company_id, 'module' => 'websites', 'record_id' => $w->id, 'kind' => $kind, 'why' => $why, 'seen_at' => now(), 'since' => $kind === 'down' ? self::began($w, $r) : now(),
            'facts' => json_encode($kind === 'down' ? array_filter(['code' => $r->code]) : ['to' => $r->certTo?->toDateString()]), 'open_key' => self::openKey($w->id, $kind), 'created_at' => now(), 'updated_at' => now()];

        return DB::transaction(function () use ($w, $r, $row, $together) {
            // دورتان معاً: الفهرسُ الفريدُ يُبقي صفّاً واحداً، ومن سُبق لا يُنبّه
            if (! DB::table('presence_checks')->insertOrIgnore($row)) return 0;
            self::tell(PresenceCheck::query()->where('open_key', $row['open_key'])->firstOrFail(), $w, $r, $together);

            return 1;
        });
    }

    /** ما زال قائماً. وشهادةٌ كانت تقترب ثم انتهت يُحدَّث تنبيهُها ولا يُرفع ثانٍ */
    private static function still(PresenceCheck $c, Website $w, SiteReading $r): void
    {
        $ended = $c->kind === 'cert' && $r->certTo?->isPast() && ! ($c->facts['past'] ?? false);
        $c->update(['seen_at' => now()] + ($ended ? ['facts' => ['past' => true] + ($c->facts ?? [])] : []));
        if ($ended) self::tell($c, $w, $r, false);
    }

    /** @param 'fixed'|'unwatched'|'off' $how */
    private static function over(PresenceCheck $c, string $how): int
    {
        $c->update(['over_at' => now(), 'ended' => $how, 'open_key' => null]);
        AlertEngine::settle(self::key($c));

        return 1;
    }

    private static function tell(PresenceCheck $c, Website $w, SiteReading $r, bool $together): void
    {
        $of = ['module' => 'websites', 'record_id' => $w->id, 'company_id' => $w->company_id, 'domain' => self::DOMAIN, 'subject' => $w->id, 'link' => self::link($w->company_id, $w->id), 'fields' => ['name'],
            'recipients' => array_values(array_unique(array_filter([$w->dev_id, $w->project_id === null ? null : Project::query()->whereKey($w->project_id)->value('manager_id'), $w->created_by])))];
        if ($c->kind === 'down') {
            AlertEngine::raise(self::key($c), ['title' => "موقعُ «{$w->name}» لا يُجيب", 'severity' => 'high', 'body' => SiteReading::said($c->why, $r->code) . '. بدأ ' . self::when($c->since) . '.'
                . ($together ? ' ولم يُجب غيرُه من المواقع التي نراقبها في الوقت نفسِه: قد يكون الانقطاعُ من عندنا.' : '')] + $of);

            return;
        }
        $past = $r->certTo->isPast();
        // التاريخُ المكتوبُ نفسُه وله قاعدةُ تنبيه: تُخبر هي، ولا يصل خبران
        if (! $past && self::typedAlike($w, $r) && AlertRule::query()->where('mod', 'websites')->where('status', 'مفعّلة')->whereIn('field', ['ssl_expiry', 'sslExpiry'])->exists()) return;
        AlertEngine::raise(self::key($c), ['title' => $past ? "انتهت شهادةُ موقع «{$w->name}»" : "شهادةُ موقع «{$w->name}» تنتهي قريباً", 'severity' => $past ? 'high' : 'medium',
            'body' => 'نهايتُها ' . $r->certTo->toDateString() . ($past ? '.' : '، بعد ' . Counted::of(max(1, (int) ceil(now()->diffInDays($r->certTo))), 'day') . '، ولم تُجدَّد بعد.') . ' قرأناها من الموقع نفسِه في ' . $r->certOn?->toDateString() . '.'] + $of);
    }

    /** أالتاريخُ المكتوبُ في السجل هو ما قِيس؟ (الفرقُ يومٌ لاختلاف المناطق) */
    public static function typedAlike(object $w, SiteReading $r): bool
    {
        return filled($w->ssl_expiry) && $r->certTo !== null && abs(Carbon::parse($w->ssl_expiry)->startOfDay()->diffInDays($r->certTo->copy()->startOfDay())) <= 1;
    }

    public static function key(PresenceCheck $c): string
    {
        return self::DOMAIN . ":check:{$c->id}";
    }

    public static function link(string $companyId, string $siteId): string
    {
        return route('presence.index', ['company' => $companyId], false) . '#s-' . $siteId;
    }

    /** «اليوم 10:05» أو «2026-12-28 10:05» */
    public static function when(?Carbon $at): string
    {
        return $at === null ? 'في وقتٍ غير معلوم' : ($at->isToday() ? 'اليوم ' . $at->format('H:i') : $at->format('Y-m-d H:i'));
    }

    private static function openKey(string $id, string $kind): string
    {
        return "websites:{$id}:{$kind}";
    }

    /** بدايةُ الانقطاع. وما طال أكثرَ مما قُرئ تُسأل عنه السلسلةُ كلُّها */
    private static function began(Website $w, SiteReading $r): ?Carbon
    {
        if ($r->fails < 12) return $r->failing;
        $all = fn () => DB::table('metric_points')->where('module', 'websites')->where('metric', 'up')->where('record_id', $w->id);
        $good = $all()->where('value', '>', 0)->max('at');
        $first = $all()->when($good !== null, fn ($q) => $q->where('at', '>', $good))->min('at');

        return $first === null ? $r->failing : Carbon::parse($first);
    }

    /** أأخفقت كلُّ المواقع معاً، وهي اثنان فأكثر؟ قد يكون اتصالُنا نحن @param array<string, SiteReading> $reads */
    private static function allAtOnce(array $reads): bool
    {
        $fresh = array_filter($reads, fn (SiteReading $r) => $r->last !== null);

        return count($fresh) > 1 && ! array_filter($fresh, fn (SiteReading $r) => $r->fails === 0 || ! in_array($r->why, ['name', 'late', 'cut', 'closed'], true));
    }
}
