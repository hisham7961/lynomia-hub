<?php

namespace App\Support\Insights\Strategy\Presence;

use App\Models\Strategy\PresenceCheck;
use App\Models\User;
use App\Support\Platform\Counted;
use App\Support\Platform\WebHost;
use Illuminate\Support\Carbon;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Presence/{PresenceAtWork,PresencePlaces}.php
 *
 * حضورُنا الرقمي كما يراه هذا القارئ، من سجلات Hub القائمة. هنا المواقعُ، والحساباتُ والعلاماتُ في `ChannelBook`.
 * وما لم يُقَس يُقال فيه «لا نعرف».
 */
final class PresenceBook
{
    /** تاريخٌ مكتوبٌ (نطاقٌ أو تسجيل) بقي له هذا يُذكر هنا. وتنبيهُه من رادار الانتهاء القائم لا من هنا */
    public const SOON_DAYS = 30;

    /** ما يُعرض من المواقع التي لا شركةَ لها، وما بقي يُقال عددُه */
    private const OWNERLESS = 50;

    /** @return array{sites: list<array<string, mixed>>, accounts: ?list<array<string, mixed>>, brands: ?list<array<string, mixed>>, twice: list<array{host: string, rows: list<array<string, mixed>>}>} null = وحدةٌ لا يقرؤها */
    public static function of(User $u, string $companyId): array
    {
        $sites = self::sites($u, $companyId);

        return ['sites' => $sites, 'accounts' => ChannelBook::accounts($u, $companyId), 'brands' => ChannelBook::brands($u, $companyId, $sites), 'twice' => self::twice($u, $companyId)];
    }

    /** @return list<array<string, mixed>> ما لا يُجيب أولاً، ثم ما ينتظر نظراً */
    public static function sites(User $u, string $companyId): array
    {
        $q = SeenRows::in($u, 'websites', $companyId);
        if ($q === null) return [];
        $all = SeenRows::get($u, 'websites', $q->orderBy('name'), ['name', 'url', 'status', 'monitorOn', 'monitorUrl', 'sslExpiry', 'lastAudit', 'domainId']);
        $ids = $all->pluck('id')->map('strval')->all();
        $watch = SeenRows::sees($u, 'websites', 'monitorOn');
        $address = SeenRows::sees($u, 'websites', 'url', 'monitorUrl');
        $typed = SeenRows::sees($u, 'websites', 'sslExpiry');
        $reads = $watch ? SiteReading::many($ids) : [];
        $open = PresenceCheck::query()->whereIn('record_id', $ids)->where('kind', 'down')->whereNull('over_at')->orderBy('id')->get()->keyBy('record_id');
        $downs = PresenceCheck::query()->whereIn('record_id', $watch ? $ids : [])->where('kind', 'down')->where('ended', 'fixed')->where('since', '>=', now()->subDays(90))->selectRaw('record_id, count(*) as n, max(over_at) as last_at')->groupBy('record_id')->get()->keyBy('record_id');
        $domains = self::domains($u, $companyId);
        $rows = [];
        foreach ($all as $w) {
            $r = $reads[$w->id] ?? SiteReading::none();
            $state = $watch ? $r->state((bool) $w->monitor_on) : 'hidden';
            $issues = $watch ? array_keys(PresenceWatch::issues($w, $r)) : [];
            $since = $state === 'down' ? $open[$w->id]->since ?? $r->failing : null;
            $rows[] = ['id' => (string) $w->id, 'name' => $w->name === null ? 'موقع' : (string) $w->name, 'site' => WebHost::site($w->url), 'host' => self::eye($w->url), 'url' => self::link($w->url), 'status' => $w->status, 'works' => PresenceWatch::meantToWork($w),
                'state' => $state, 'issues' => $issues, 'said' => $state === 'unread' && $address && ! self::whole(trim((string) ($w->monitor_url ?: $w->url))) ? 'رابطُه لا يبدأ بـhttps://، فلا يُفحص. أكمله في سجلِّه.' : self::said($r, $state, $since),
                'since' => $since, 'last' => $r->last, 'percent' => $w->monitor_on ? $r->percent() : null, 'checks' => $r->checks, 'checked_since' => $r->since?->toDateString(),
                'downs' => (int) ($downs[$w->id]->n ?? 0), 'down_last' => isset($downs[$w->id]) ? Carbon::parse($downs[$w->id]->last_at)->toDateString() : null,
                'cert' => self::cert($w, $r, $typed), 'domain' => $domains === null ? null : self::domainOf($w, $domains), 'domains_seen' => $domains !== null, 'audit' => $w->last_audit === null ? null : Carbon::parse($w->last_audit)->toDateString()];
        }
        $rank = fn (array $s) => [in_array('down', $s['issues'], true) ? 0 : 1, in_array('cert', $s['issues'], true) ? 0 : 1, $s['works'] ? 0 : 1, in_array($s['state'], ['unwatched', 'unread'], true) ? 0 : 1];
        usort($rows, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $rows;
    }

    /** كم موقعاً يُجيب مما نراقبه، وما لا نعرفه @param list<array<string, mixed>> $sites @return array{of: int, up: int, unknown: int, last: ?Carbon} */
    public static function stand(array $sites): array
    {
        $live = array_filter($sites, fn ($s) => $s['works']);
        $known = array_filter($live, fn ($s) => in_array($s['state'], ['up', 'down', 'shaky'], true));

        return ['of' => count($known), 'up' => count(array_filter($known, fn ($s) => $s['state'] === 'up')), 'unknown' => count($live) - count($known), 'last' => collect($live)->max('last')];
    }

    /**
     * ما يحتاج نظراً الآن، الأشدُّ أولاً
     *
     * @param  array{sites: list<array<string, mixed>>, accounts: ?list<array<string, mixed>>, brands: ?list<array<string, mixed>>, twice: list<array{host: string, rows: list<array<string, mixed>>}>}  $all
     * @return list<array{kind: string, id: ?string, said: string, why: string}>
     */
    public static function needs(array $all): array
    {
        $out = $domains = [];
        $add = function (string $kind, ?string $id, string $said, string $why) use (&$out) {
            $out[] = ['kind' => $kind, 'id' => $id, 'said' => $said, 'why' => $why];
        };
        foreach ($all['sites'] as $s) if (in_array('down', $s['issues'], true)) $add('down', $s['id'], "«{$s['name']}» لا يُجيب", $s['said']);
        foreach ($all['sites'] as $s) if (in_array('cert', $s['issues'], true)) $add('cert', $s['id'], "شهادةُ «{$s['name']}» " . ($s['cert']['past'] ? 'انتهت' : 'تنتهي قريباً'), $s['cert']['said']);
        foreach ($all['sites'] as $s) {
            $d = $s['domain'];
            if (! $s['works'] || $d === null || ! $d['near'] || isset($domains[$d['id']])) continue;
            $domains[$d['id']] = true;   // موقعان على نطاقٍ واحد: خبرٌ واحد
            $add('domain', $s['id'], 'نطاقُ ' . ($d['name'] ?? "«{$s['name']}»") . ($d['past'] ? ' انتهى' : ' ينتهي قريباً'), $d['said']);
        }
        foreach ($all['twice'] as $t) $add('twice', null, "{$t['host']} له أكثرُ من سجلّ", 'انقل ما تحتاجه إلى سجلٍّ واحدٍ واحذف الباقي بيدك.');
        foreach ($all['sites'] as $s) if ($s['works'] && $s['state'] === 'unwatched') $add('unwatched', $s['id'], "«{$s['name']}» لا نراقبه", 'لا نعرف إن كان يُجيب.');
        foreach ($all['accounts'] ?? [] as $a) if ($a['quiet']) $add('quiet', $a['id'], "{$a['name']} ساكن", $a['post_said']);
        foreach ($all['brands'] ?? [] as $b) if ($b['tm_near']) $add('tm', $b['id'], "تسجيلُ علامة «{$b['name']}» " . ($b['tm_past'] ? 'انتهى' : 'ينتهي قريباً'), $b['tm']);
        foreach ($all['brands'] ?? [] as $b) if ($b['loose']) $add('brand_site', $b['id'], "موقعُ علامة «{$b['name']}» بلا سجلّ", "{$b['host']} ليس بين المواقع المسجَّلة، فلا يُراقَب.");

        return $out;
    }

    /**
     * نطاقاتٌ لها أكثرُ من سجلٍّ يراه القارئ، وأحدُها لهذه الشركة. يُعرض ما في كلٍّ ليدمجه إنسان
     *
     * @return list<array{host: string, rows: list<array<string, mixed>>}>
     */
    public static function twice(User $u, string $companyId): array
    {
        $mine = SeenRows::in($u, 'websites', $companyId);
        if ($mine === null || ! SeenRows::sees($u, 'websites', 'url')) return [];
        $hosts = $mine->where('site_host', '!=', '')->distinct()->orderBy('site_host')->pluck('site_host')->all();
        $all = SeenRows::get($u, 'websites', hub_read('websites', $u)->whereIn('site_host', $hosts)->orderBy('site_host')->orderBy('created_at'), ['name', 'url', 'status'], ['site_host', 'company_id', 'created_at']);
        $twice = $all->groupBy('site_host')->filter(fn ($g) => $g->count() > 1);
        $refs = self::refs($u, $twice->flatten()->pluck('id')->map('strval')->all());
        $out = [];
        foreach ($twice as $site => $rows) {
            $out[] = ['host' => WebHost::shown((string) $site), 'rows' => $rows->map(fn ($w) => ['id' => (string) $w->id, 'name' => $w->name === null ? 'موقع' : (string) $w->name, 'url' => (string) $w->url,
                'here' => $w->company_id === $companyId, 'said' => implode('، ', array_filter([$w->status, $w->company_id === $companyId ? null : ($w->company_id === null ? 'بلا شركة' : 'لشركةٍ أخرى'), 'أُضيف في ' . Carbon::parse($w->created_at)->toDateString(),
                    isset($refs[$w->id]) ? 'يشير إليه: ' . implode('، ', array_map(fn ($l, $n) => "{$l} {$n}", array_keys($refs[$w->id]), $refs[$w->id])) : 'لا يشير إليه سجلٌّ مما تقرؤه'])) . '.'])->values()->all()];
        }

        return $out;
    }

    /** مواقعُ يراها ولا شركةَ لها: لا تظهر في صفحة شركة @return array{rows: list<array{id: string, name: string, host: ?string}>, more: int} */
    public static function ownerless(User $u): array
    {
        $q = hub_read('websites', $u)?->whereNull('company_id');
        if ($q === null) return ['rows' => [], 'more' => 0];
        $total = (clone $q)->count();
        $rows = SeenRows::get($u, 'websites', $q->orderBy('name')->limit(self::OWNERLESS), ['name', 'url'])->map(fn ($w) => ['id' => (string) $w->id, 'name' => $w->name === null ? 'موقع' : (string) $w->name, 'host' => self::eye($w->url)])->values()->all();

        return ['rows' => $rows, 'more' => $total - count($rows)];
    }

    // ── داخليّ ──

    /** عنوانُ الموقع كما يُقرأ، وما ليس نطاقاً (رقمُ جهاز) كما هو */
    private static function eye(?string $url): ?string
    {
        $site = WebHost::site($url);

        return $site !== null ? WebHost::shown($site) : WebHost::of($url);
    }

    /** رابطٌ يُفتح: ما كُتب بلا مخططٍ (`shop.com`) يُكمَل، وما لا يُفتح في متصفحٍ null */
    private static function link(?string $url): ?string
    {
        if (WebHost::of($url) === null) return null;
        $url = trim((string) $url);
        $safe = hub_safe_url(preg_match('~^[a-z][a-z0-9+.-]*:(?!\d)~i', $url) ? $url : 'https://' . ltrim($url, '/'));

        return self::whole($safe) ? $safe : null;
    }

    private static function whole(string $url): bool
    {
        return preg_match('~^https?://~i', $url) === 1;
    }

    private static function said(SiteReading $r, string $state, ?Carbon $since): string
    {
        $at = $r->last === null ? '' : 'آخرُ فحصٍ ' . PresenceWatch::when($r->last) . '.';

        return match ($state) {
            'up' => 'يُجيب. ' . $at,
            'down' => 'لا يُجيب منذ ' . PresenceWatch::when($since) . ': ' . SiteReading::said($r->why, $r->code) . '.',
            'shaky' => 'لم يُجب في آخر فحص: ' . SiteReading::said($r->why, $r->code) . '. ننتظر فحصاً آخر قبل أن نقول إنه متوقف.',
            'shut' => SiteReading::said($r->why, $r->code) . '، فلا نعرف ما يراه الزائر.',
            'unread' => $r->lastEver === null ? 'لم يُفحص بعد، فلا نعرف إن كان يُجيب.' : 'لا فحصَ منذ ' . PresenceWatch::when($r->lastEver) . '، فلا نعرف حالَه الآن.',
            'hidden' => 'حالُ مراقبته محجوبٌ عن دورك.',
            default => 'لا نراقبه، فلا نعرف إن كان يُجيب.',
        };
    }

    /** @return array{to: ?string, near: bool, past: bool, said: string, typed: ?string, differs: bool}|null null = لم تُقَس ولم تُكتب */
    private static function cert(object $w, SiteReading $r, bool $seesTyped): ?array
    {
        $typed = $w->ssl_expiry === null ? null : Carbon::parse($w->ssl_expiry)->toDateString();
        if ($r->certTo === null) return $typed === null ? null : ['to' => null, 'near' => false, 'past' => false, 'said' => "كُتب في السجل أنها تنتهي في {$typed}، ولم نقسها.", 'typed' => $typed, 'differs' => false];
        $to = $r->certTo->toDateString();
        $past = $r->certTo->isPast();
        $left = (int) today()->diffInDays($r->certTo->copy()->startOfDay());   // كما يعدّها من يقرأ التاريخين

        return ['to' => $to, 'near' => $r->certNear(), 'past' => $past, 'said' => ($past ? "انتهت في {$to}" : "تنتهي في {$to}، " . ($left < 1 ? 'وهو اليوم' : 'بعد ' . Counted::of($left, 'day'))) . '. قرأناها من الموقع في ' . $r->certOn?->toDateString() . '.',
            'typed' => $typed, 'differs' => $seesTyped && ! PresenceWatch::typedAlike($w, $r)];
    }

    /** نطاقاتُ الشركة المسجَّلة، أو null لمن لا يراها @return array{ids: array<string, object>, names: array<string, object>}|null */
    private static function domains(User $u, string $companyId): ?array
    {
        $q = SeenRows::in($u, 'domains', $companyId);
        if ($q === null || ! SeenRows::sees($u, 'domains', 'expiry')) return null;
        $all = SeenRows::get($u, 'domains', $q->orderBy('created_at'), ['name', 'expiry']);
        $out = ['ids' => $all->keyBy('id')->all(), 'names' => []];
        foreach ($all as $d) if (($h = WebHost::of($d->name)) !== null) $out['names'][$h] ??= $d;

        return $out;
    }

    /**
     * نطاقُ الموقع: الذي رُبط به، وإلا الذي اسمُه اسمُ الموقع أو أصلُه
     *
     * @param  array{ids: array<string, object>, names: array<string, object>}  $domains
     * @return ?array{id: string, name: ?string, said: string, until: string, past: bool, near: bool}
     */
    private static function domainOf(object $w, array $domains): ?array
    {
        $d = $domains['ids'][(string) $w->domain_id] ?? null;
        for ($h = (string) WebHost::of($w->url); $d === null && str_contains($h, '.'); $h = substr($h, strpos($h, '.') + 1)) $d = $domains['names'][$h] ?? null;
        if ($d === null || blank($d->expiry)) return null;
        $until = Carbon::parse($d->expiry);
        $past = $until->lt(today());

        return ['id' => (string) $d->id, 'name' => $d->name === null ? null : (string) $d->name, 'said' => ($past ? 'انتهى في ' : 'ينتهي في ') . $until->toDateString() . '، كما كُتب في سجله.', 'until' => $until->toDateString(), 'past' => $past, 'near' => $until->lte(today()->addDays(self::SOON_DAYS))];
    }

    /** ما يشير إلى كلِّ سجلٍّ مما يقرؤه القارئ @param list<string> $ids @return array<string, array<string, int>> السجلُّ ⇒ اسمُ الوحدة ⇒ العدد */
    private static function refs(User $u, array $ids): array
    {
        $out = [];
        if ($ids === []) return $out;
        foreach (hub_modules() as $key => $def) {
            foreach ($def['fields'] ?? [] as $f) {
                if (($f['ref'] ?? null) !== 'websites' || ! empty($f['multi']) || ! SeenRows::sees($u, (string) $key, (string) $f['key'])) continue;
                foreach (hub_read((string) $key, $u)?->whereIn($f['col'], $ids)->selectRaw("{$f['col']} as site, count(*) as n")->groupBy($f['col'])->pluck('n', 'site') ?? [] as $id => $n) $out[$id][$def['label']] = ($out[$id][$def['label']] ?? 0) + (int) $n;
            }
        }

        return $out;
    }
}
