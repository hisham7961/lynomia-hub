<?php

namespace App\Support\Research\Way;

use App\Support\Platform\SchemaCache;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\Sites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

/**
 * **بابُ قراءة صفحةٍ من خارج Hub** (C-049). GET وحدَه، فوق `hub_outbound_ok`، ولكلِّ زيارةٍ سطرٌ في `outside_visits`، قُبلت أو رُدّت.
 *
 * - **كلُّ قفزةٍ تُفحص كأنها الأولى** ويُثبَّت اتصالُها على العنوان المُجاز: تحويلٌ إلى عنوانٍ داخليّ يُردّ ولو جاء ثالثاً.
 * - **السقفُ أثناء التنزيل**: ما زاد يُقطع اتصالُه ولا يُحمَّل ثم يُقصّ، ويُعاد ما وصل وعليه `cut`. ولا يُطلب ضغطٌ ولا يُقبل، فلا
 *   تصير كيلوبايتاتٌ مضغوطةٌ غيغابايتاتٍ بعد السقف.
 * - **قبل كلِّ طلبٍ وبين كلِّ قفزتين** يُسأل مفتاحُ الإيقاف والمواقعُ المغلقةُ والدورُ وحدودُ اليوم (`Manners`، C-050).
 * - **لا يُقرأ بـ`stream`**: قارئُ التدفّق في المكتبة غيرُ curl فيتجاهل تثبيتَ العنوان، ويعود تقلّبُ DNS بين الفحص والاتصال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Way/Door.php
 */
final class Door
{
    public const TABLE = 'outside_visits';

    /** أيّامُ بقاء سطر الزيارة (`hub:automation`) */
    public const KEEP_DAYS = 90;

    private const CONNECT_SECONDS = 5;

    /**
     * @param  string  $for  لمن الزيارة: `project_site` …
     * @param  ?\Closure(string): bool  $host  أيُسمح بهذا المضيف؟ يُسأل في كلِّ قفزة
     * @param  ?\Closure(string): ?string  $barred  لماذا لا يُطلب هذا العنوان؟ يُسأل في كلِّ قفزة، و`null` = يُطلب
     * @param  bool  $strange  موقعٌ ليس لنا: لا عنوانَ داخليّاً ولو أُجيز لمراقبة خوادمنا، ولا منفذَ غيرُ منفذ الويب. وما جاء مضغوطاً مع أنّا لم نطلبه يُفكّ حتى السقف
     * @param  ?Errand  $errand  لأيِّ شركةٍ تُقرأ، وأتُحسب من حدِّ اليوم
     * @return array{ok: bool, url: string, status: ?int, type: string, body: string, bytes: int, cut: bool, error: ?string, ms: int}
     */
    public static function get(string $url, string $for, string $agent, int $maxBytes, int $seconds, int $redirects = 3, ?\Closure $host = null, string $accept = 'text/html', ?\Closure $barred = null, bool $strange = false, ?Errand $errand = null): array
    {
        $t0 = microtime(true);
        $asked = $url;
        $errand ??= new Errand;
        $been = null;
        $slept = 0.0;
        $out = ['ok' => false, 'url' => $url, 'status' => null, 'type' => '', 'body' => '', 'bytes' => 0, 'cut' => false, 'error' => 'TOO_MANY_REDIRECTS'];
        for ($hop = 0; $hop <= $redirects; $hop++) {
            $out['url'] = $url;
            if ($host !== null && ! $host((string) parse_url($url, PHP_URL_HOST))) { $out['error'] = 'OFFSITE_REDIRECT'; break; }
            if ($barred !== null && ($why = $barred($url)) !== null) { $out['error'] = $why; break; }
            $gate = hub_outbound_ok($url, $strange);
            if (! $gate['ok'] || ($strange && ! in_array(parse_url($url, PHP_URL_PORT), [null, 80, 443], true))) { $out['error'] = 'OUTBOUND_BLOCKED'; break; }
            $site = Sites::of($url);
            $before = microtime(true);
            if (($why = Manners::whyNot($url, $errand, $strange, $been !== $site)) !== null) { $out['error'] = $why; break; }
            $been = $site;
            $slept += microtime(true) - $before;   // انتظارُ الدور ليس من مهلة الموقع
            $left = $seconds - (microtime(true) - $t0 - $slept);
            if ($left <= 0) { $out['error'] = 'CONNECT'; break; }

            $got = self::once($url, $gate['ip'], $agent, $accept, $maxBytes, $left, $strange);
            $out = $got + $out;
            if ($strange) Manners::heard($url, $got['status'], $got['wait'] ?? null, $errand);
            if ($got['error'] !== null) break;
            if ($got['status'] < 300 || $got['status'] >= 400 || $got['to'] === '') {
                $out['ok'] = $got['status'] >= 200 && $got['status'] < 300;
                if (! $out['ok']) $out['error'] = 'HTTP_' . $got['status'];
                break;
            }
            $next = self::absolute($got['to'], $url);
            if ($next === null) { $out['error'] = 'BAD_REDIRECT'; break; }
            $url = $next;
            $out['error'] = 'TOO_MANY_REDIRECTS';
        }
        unset($out['to'], $out['wait']);
        if (! $out['ok']) $out['body'] = '';
        $out['ms'] = (int) round((microtime(true) - $t0) * 1000);
        self::note($asked, $for, min($hop, $redirects), $out, $errand->company);

        return $out;
    }

    /** @return array{status: ?int, type: string, body: string, bytes: int, cut: bool, error: ?string, to: string, wait?: ?int} */
    private static function once(string $url, ?string $ip, string $agent, string $accept, int $max, float $seconds, bool $strange): array
    {
        $head = null;
        $kept = null;
        $sink = fopen('php://temp/maxmemory:' . ($max + 65536), 'w+b');
        $over = function (int $total, int $done) use (&$kept, $sink, $max): void {
            if ($done <= $max) return;
            rewind($sink);
            $kept = (string) stream_get_contents($sink, $max);
            throw new \OverflowException('over the ceiling');
        };
        try {
            $res = Http::withOptions(['allow_redirects' => false, 'curl' => hub_resolve_pin($url, $ip), 'decode_content' => false, 'sink' => $sink, 'progress' => $over,
                'on_headers' => function (ResponseInterface $r) use (&$head): void { $head = $r; }])
                ->connectTimeout(self::CONNECT_SECONDS)->timeout(max(1, (int) ceil($seconds)))->withHeaders(['User-Agent' => $agent, 'Accept' => $accept, 'Accept-Encoding' => 'identity'])->get($url);
            $head = $res->toPsrResponse();
            $body = $kept ?? (string) $res->body();
        } catch (\Throwable) {
            // مقطوعٌ عند السقف وقد عُرفت ترويستُه: ما وصل منه يُقرأ
            if ($kept === null || $head === null) return ['status' => $head?->getStatusCode(), 'type' => '', 'body' => '', 'bytes' => 0, 'cut' => false, 'error' => 'CONNECT', 'to' => ''];
            $body = $kept;
        }
        $cut = $kept !== null || strlen($body) > $max;
        $packed = strtolower(trim($head->getHeaderLine('Content-Encoding')));
        if ($strange && ! $cut && ($open = self::unpack($body, $packed, $max)) !== null) [$body, $packed, $cut] = [$open, '', strlen($open) > $max];
        if (! in_array($packed, ['', 'identity'], true)) return ['status' => $head->getStatusCode(), 'type' => '', 'body' => '', 'bytes' => strlen($body), 'cut' => $cut, 'error' => 'COMPRESSED', 'to' => ''];

        return ['status' => $head->getStatusCode(), 'type' => strtolower($head->getHeaderLine('Content-Type')), 'body' => substr($body, 0, $max), 'bytes' => min(strlen($body), $max),
            'cut' => $cut, 'error' => null, 'to' => $head->getHeaderLine('Location'),
            'wait' => ctype_digit($after = trim($head->getHeaderLine('Retry-After'))) ? (int) min(86400, (float) $after) : null];
    }

    /** يُفكّ حتى يجاوز السقفَ ويقف. null = ضغطٌ لا نعرفه أو ملفٌّ معطوب */
    private static function unpack(string $body, string $as, int $max): ?string
    {
        if (! in_array($as, ['gzip', 'x-gzip', 'deflate'], true)) return null;
        $z = inflate_init($as === 'deflate' ? ZLIB_ENCODING_DEFLATE : ZLIB_ENCODING_GZIP);
        $out = '';
        foreach ($z === false ? [] : str_split($body, 8192) as $part) {
            $more = @inflate_add($z, $part);
            if ($more === false) return null;
            $out .= $more;
            if (strlen($out) > $max) break;
        }

        return $z === false ? null : $out;
    }

    /** السطر: أين ومتى وما الردّ، بلا المحتوى. وما بعد «؟» في الرابط وبياناتُ الدخول فيه لا تُحفظ: قد تكون سرّاً @param array<string, mixed> $out */
    private static function note(string $asked, string $for, int $hops, array $out, ?string $company): void
    {
        if (! SchemaCache::hasTable(self::TABLE)) return;
        DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'purpose' => mb_substr($for, 0, 40), 'url' => self::bare($asked), 'final_url' => $hops > 0 ? self::bare((string) $out['url']) : null, 'hops' => $hops,
            'result' => $out['ok'] ? ($out['cut'] ? 'CUT' : 'OK') : mb_substr((string) $out['error'], 0, 40), 'http_status' => $out['status'], 'bytes' => $out['bytes'], 'ms' => $out['ms'], 'created_at' => now()]
            + (SchemaCache::hasColumn(self::TABLE, 'company_id') ? ['company_id' => $company] : []));
    }

    private static function bare(string $url): string
    {
        $p = parse_url($url);
        if (! is_array($p) || ! isset($p['host'])) return '';

        return mb_substr(mb_scrub(($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '/')) . (isset($p['query']) ? '?…' : ''), 0, 500);
    }

    public static function absolute(string $href, string $base): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '') return null;
        if (preg_match('#^https?://#i', $href)) return $href;
        $scheme = parse_url($base, PHP_URL_SCHEME) ?: 'https';
        if (str_starts_with($href, '//')) return $scheme . ':' . $href;
        $host = parse_url($base, PHP_URL_HOST);
        if (! $host) return null;
        $port = parse_url($base, PHP_URL_PORT);
        $root = $scheme . '://' . $host . ($port ? ':' . $port : '');
        if (str_starts_with($href, '/')) return $root . $href;
        if (str_starts_with($href, '?')) return $root . ((string) parse_url($base, PHP_URL_PATH) ?: '/') . $href;

        $dir = rtrim(str_contains((string) parse_url($base, PHP_URL_PATH), '/')
            ? substr((string) parse_url($base, PHP_URL_PATH), 0, strrpos((string) parse_url($base, PHP_URL_PATH), '/') + 1) : '/', '/') . '/';

        return $root . $dir . ltrim($href, './');
    }

    public static function prune(): int
    {
        return SchemaCache::hasTable(self::TABLE) ? DB::table(self::TABLE)->where('created_at', '<', now()->subDays(self::KEEP_DAYS)->toDateTimeString())->delete() : 0;
    }
}
