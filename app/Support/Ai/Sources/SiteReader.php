<?php

namespace App\Support\Ai\Sources;

use App\Support\Research\Rules\Manners;
use App\Support\Research\Way\Door;
use App\Support\Research\Way\Errand;

/**
 * **زائرُ موقع المشروع** — «يدخل الرابط ويشوف المشروع» (docs/ai-hub/47 §العمود ج).
 *
 * يقرأ الصفحةَ الرئيسيّة وحتى `ai.sources_site_pages` صفحةً داخليّةً من روابطها **على النطاق نفسِه**،
 * ويستخرج العنوانَ والوصفَ والعناوينَ والنصَّ المرئيّ، ويسجّل الصفحاتِ المعطوبة. وبحرّاسٍ لا تُتجاوز:
 *  - **كلُّ طلبٍ من بابٍ واحد (`Door`)**: لا عناوينَ خاصّةً ولا داخليّة (SSRF) في أيِّ قفزة، والسقفُ يُقطع عنده التنزيل، ولكلِّ زيارةٍ سطر.
 *  - **التحويلُ** ثلاثُ قفزاتٍ على الأكثر، وعلى النطاق نفسِه (أو `www.` منه) وحدَه.
 *  - **`robots.txt` محترَم** (`RobotsRules`)، و`text/html` وحدَه، وحجمٌ محدود، ومهلةٌ قصيرة.
 *  - **وعنوانٌ كتبه إنسانٌ ليس لمشروعٍ لنا** يُقرأ بـ`strict`: لا عنوانَ داخليّاً ولو أُجيز لمراقبة خوادمنا، ولا منفذَ غيرُ
 *    منفذ الويب، وكلُّ قفزةٍ تُسأل عنها قواعدُ الموقع، وما جاوز الحدَّ يُقطع ولا يُقرأ بعضُه.
 * ونصُّ الموقع **بياناتٌ غيرُ موثوقة** — يُسيَّج عند إرساله للنموذج ولا يُنفَّذ منه شيء.
 */
final class SiteReader
{
    public const UA = 'LynomiaHub-SiteReader/1.0';

    public const MAX_BYTES = 2 * 1024 * 1024;

    public const PAGE_CHARS = 15000;

    public const MAX_REDIRECTS = 3;

    public const TIMEOUT = 10;

    public static function maxPages(): int
    {
        return max(0, min(20, (int) setting('ai.sources_site_pages', 8)));
    }

    /**
     * `held` = لم نطلبها أو توقّفنا في وسطها لسببٍ من عندنا (`Manners::OURS`): لا يُقال عن الموقع شيء، ولا يُحفظ بعضُه.
     *
     * @return array{status: string, http_status: ?int, error: ?string, pages: list<array>, meta: array, text: string}
     */
    public static function read(string $url, ?string $company = null): array
    {
        $url = trim($url);
        if (! preg_match('#^https?://#i', $url)) $url = 'https://' . ltrim($url, '/');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') return self::fail('INVALID_URL');

        $errand = new Errand($company);
        $rules = self::robots($url, company: $company);
        if (! $rules->allows($url)) return ['status' => 'blocked', 'http_status' => null, 'error' => 'ROBOTS', 'pages' => [], 'meta' => [], 'text' => ''];

        $home = self::fetch($url, $host, errand: $errand);
        if (Manners::ours($home['error'])) return self::held((string) $home['error']);
        if ($home['html'] === null) {
            return ['status' => 'failed', 'http_status' => $home['status'], 'error' => $home['error'], 'pages' => [$home['row']], 'meta' => [], 'text' => ''];
        }

        $parsed = self::parse($home['html'], $home['url']);
        $pages = [$home['row'] + ['title' => $parsed['title'], 'chars' => mb_strlen($parsed['text'])]];
        $texts = [self::block($home['url'], $parsed)];
        $broken = [];

        $seen = [self::key($home['url']) => true];
        foreach ($parsed['links'] as $link) {
            if (count($pages) > self::maxPages()) break;
            $k = self::key($link);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            if (! $rules->allows($link)) continue;

            $p = self::fetch($link, $host, errand: $errand);
            if (Manners::ours($p['error'])) return self::held((string) $p['error']);
            if ($p['html'] === null) {
                $pages[] = $p['row'];
                if (in_array($p['status'], [404, 410, 500, 502, 503], true)) $broken[] = ['url' => $link, 'status' => $p['status']];
                continue;
            }
            $pp = self::parse($p['html'], $p['url']);
            $pages[] = $p['row'] + ['title' => $pp['title'], 'chars' => mb_strlen($pp['text'])];
            $texts[] = self::block($p['url'], $pp);
        }

        return [
            'status' => 'ok', 'http_status' => $home['status'], 'error' => null, 'pages' => $pages,
            'meta' => ['title' => $parsed['title'], 'description' => $parsed['description'], 'lang' => $parsed['lang'], 'broken' => $broken],
            'text' => DocumentText::clean(implode("\n\n", $texts)),
        ];
    }

    /**
     * طلبٌ واحدٌ بحرّاسه — والتحويلُ يدويٌّ على النطاق نفسِه.
     *
     * @return array{html: ?string, url: string, status: ?int, error: ?string, row: array}
     */
    public static function fetch(string $url, string $host, bool $strict = false, ?RobotsRules $rules = null, ?Errand $errand = null): array
    {
        // وبـ`strict` لا تطول القراءةُ كلُّها بقفزاتها عن ضعف المهلة، والمقطوعُ عند السقف لا يُقارَن بعضُه
        $r = Door::get($url, $strict ? 'watched_page' : 'project_site', self::UA, self::MAX_BYTES, $strict ? 2 * self::TIMEOUT : self::TIMEOUT, self::MAX_REDIRECTS, fn (string $h) => self::sameSite($h, $host),
            barred: $rules === null ? null : fn (string $at) => $rules->allows($at) ? null : 'ROBOTS', strange: $strict, errand: $errand);
        $error = match (true) {
            ! $r['ok'] => $r['error'],
            ! str_contains($r['type'], 'text/html') => 'NOT_HTML',
            $strict && $r['cut'] => 'TOO_BIG',
            default => null,
        };

        return ['html' => $error === null ? self::utf8($r['body'], $r['type']) : null, 'url' => $r['url'], 'status' => $r['status'], 'error' => $error,
            'row' => ['url' => $r['url'], 'status' => $r['status']] + ($error === null ? [] : ['error' => $error]) + ['ms' => $r['ms']] + ($r['cut'] ? ['cut' => true] : [])];
    }

    /** بترميز UTF-8 كما أعلنه الردُّ أو الصفحة. صفحاتٌ عربيةٌ قديمة ما زالت بـwindows-1256 */
    private static function utf8(string $html, string $type): string
    {
        if (mb_check_encoding($html, 'UTF-8')) return $html;
        $said = preg_match('/charset=["\']?\s*([\w-]+)/i', $type . ' ' . substr($html, 0, 4096), $m) ? $m[1] : 'windows-1252';
        $out = @iconv($said, 'UTF-8//IGNORE', $html);

        return is_string($out) && $out !== '' ? $out : mb_scrub($html, 'UTF-8');
    }

    /**
     * صفحةٌ ⇐ عنوانٌ ووصفٌ ولغةٌ وعناوينُ ونصٌّ مرئيٌّ وروابطُ داخليّة. تعابيرُ نمطيّة لا `DOMDocument`
     * (HTML مشوّه لا يُسقطها، ولا كيانات خارجيّة).
     *
     * @return array{title: string, description: string, lang: string, headings: list<string>, text: string, links: list<string>}
     */
    public static function parse(string $html, string $base): array
    {
        $txt = fn (string $s) => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m);
        $title = mb_substr($txt($m[1] ?? ''), 0, 200);
        preg_match('#<meta[^>]+name=["\']description["\'][^>]*content=["\']([^"\']*)#i', $html, $d);
        preg_match('#<html[^>]*\blang=["\']([a-zA-Z-]{2,10})#i', $html, $l);
        preg_match_all('#<h[1-3][^>]*>(.*?)</h[1-3]>#is', $html, $h);
        $headings = array_values(array_filter(array_map(fn ($x) => mb_substr($txt($x), 0, 160), $h[1] ?? [])));

        $links = [];
        preg_match_all('~<a\s[^>]*href=["\']([^"\'#]+)~i', $html, $a);
        foreach ($a[1] ?? [] as $href) {
            if (preg_match('#^(mailto|tel|javascript|data):#i', $href)) continue;
            if (preg_match('#\.(jpe?g|png|gif|svg|webp|pdf|zip|rar|mp4|mp3|css|js|ico|xml)(\?|$)#i', $href)) continue;
            $abs = Door::absolute($href, $base);
            if ($abs !== null && self::sameSite((string) parse_url($abs, PHP_URL_HOST), strtolower((string) parse_url($base, PHP_URL_HOST)))) {
                $links[self::key($abs)] = $abs;
            }
        }

        $text = self::text($html);

        return ['title' => $title, 'description' => mb_substr($txt($d[1] ?? ''), 0, 300), 'lang' => strtolower($l[1] ?? ''),
            'headings' => array_slice($headings, 0, 30), 'text' => mb_substr($text, 0, self::PAGE_CHARS), 'links' => array_values($links)];
    }

    /** ما يقرؤه الزائرُ في الصفحة، سطراً سطراً */
    public static function text(string $html, int $most = DocumentText::MAX_CHARS): string
    {
        $body = (string) preg_replace('#<(script|style|noscript|svg|template|iframe)\b[^>]*>.*?</\1>#is', ' ', $html);
        $body = (string) preg_replace('#<head\b[^>]*>.*?</head>#is', ' ', $body);
        $body = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr|/section|/article)\b[^>]*>#i', "\n", $body);

        return DocumentText::clean(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $most);
    }

    /**
     * قواعدُ الموقع لقارئنا. ما ليس عنده ملفٌّ (٤٠٤ وأمثالُها) لا يمنع شيئاً. وما تعذّرت قراءتُه يُقال في `unread` لمن
     * طلب `strict`، ولمواقع مشاريعنا لا يمنع كما كان.
     */
    public static function robots(string $url, bool $strict = false, ?string $company = null, bool $own = false): RobotsRules
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $at = parse_url($url, PHP_URL_SCHEME) . '://' . $host . (($port = parse_url($url, PHP_URL_PORT)) ? ':' . $port : '') . '/robots.txt';
        $r = Door::get($at, $strict ? 'watched_robots' : 'project_robots', self::UA, RobotsRules::MAX_BYTES, 5, self::MAX_REDIRECTS, fn (string $h) => self::sameSite($h, $host), 'text/plain', strange: $strict, errand: Errand::rules($company, $own));
        if ($r['ok']) return RobotsRules::of($r['body'], self::UA);
        $none = str_starts_with((string) $r['error'], 'HTTP_4') && ! in_array($r['status'], [401, 403, 429], true);

        return $strict && ! $none ? RobotsRules::unread((string) $r['error']) : RobotsRules::none();
    }

    /** النطاقُ نفسُه أو `www.` منه/إليه — لا نطاقاتٌ فرعيّةٌ أخرى ولا غريبة */
    public static function sameSite(string $a, string $b): bool
    {
        $n = fn (string $h) => preg_replace('/^www\./', '', strtolower($h));

        return $a !== '' && $n($a) === $n($b);
    }

    /** مفتاحُ الصفحة: بلا الجزء (#) وبلا الشرطة الأخيرة */
    private static function key(string $url): string
    {
        $u = strtolower((string) preg_replace('/#.*$/', '', $url));

        return rtrim((string) preg_replace('#^https?://(www\.)?#', '', $u), '/');
    }

    private static function block(string $url, array $p): string
    {
        return '## ' . ($p['title'] !== '' ? $p['title'] : $url) . "\n"
            . ($p['description'] !== '' ? $p['description'] . "\n" : '')
            . ($p['headings'] !== [] ? '• ' . implode(' • ', array_slice($p['headings'], 0, 12)) . "\n" : '')
            . $p['text'];
    }

    private static function held(string $why): array
    {
        return ['status' => 'held'] + self::fail($why);
    }

    private static function fail(string $error): array
    {
        return ['status' => 'failed', 'http_status' => null, 'error' => $error, 'pages' => [], 'meta' => [], 'text' => ''];
    }
}
