<?php

namespace App\Support\Platform;

/**
 * الأصل (`site`): premier-dash bcbd06372 backend/app/Domain/Strategy/Parties/PublicPlace.php
 *
 * نطاقُ العنوان بصورةٍ واحدة: أحرفٌ صغيرة، بلا `www`، والعربيُّ منه كما يطلبه المتصفح (`xn--…`). به يُعرف أن عنوانين
 * لموقعٍ واحد. ونطاقٌ فرعيٌّ آخر (`shop.`) موقعٌ آخر.
 */
final class WebHost
{
    /** أماكنُ يتقاسم نطاقَها كثيرون (متاجرُ سلة، صفحاتُ Google…): صاحبُ الموقع فيها يُعرف بالمسار لا بالنطاق وحدَه */
    private const SHARED = '/(?:^|\.)(?:instagram|facebook|fb|tiktok|twitter|x|youtube|youtu|linkedin|pinterest|snapchat|threads|telegram|t|wa|whatsapp|linktr|amazon|noon|ebay|etsy|alibaba|aliexpress|talabat|jumia|souq|walmart|temu|shein|indiamart|salla|google|goo|apple|microsoft|huawei|wikipedia|medium|github|trustpilot|tripadvisor|crunchbase|yelp|bayt|glassdoor|reddit|quora|vimeo|issuu|scribd)\.(?:[a-z]{2,4}|com?\.[a-z]{2})$/';

    /**
     * هويّةُ الموقع: نطاقُه، ومعه المسارُ حيث يتقاسم النطاقَ كثيرون. null لما ليس نطاقاً (رقمُ جهازٍ أو اسمٌ داخليّ)
     */
    public static function site(?string $url): ?string
    {
        $host = self::of($url);
        if ($host === null || ! str_contains($host, '.') || str_contains($host, ':') || filter_var($host, FILTER_VALIDATE_IP)) return null;
        $id = $host;
        if (preg_match(self::SHARED, $host) && preg_match('~^(?:[a-z][a-z0-9+.-]*:)?(?://)?[^/?#]+([^?#]*)(?:\?([^#]*))?~iu', trim((string) $url), $m)) {
            // الأحرفُ العربيةُ مُرمَّزةً، فلا تسوّي القاعدةُ بين همزةٍ وألف
            $path = array_filter(explode('/', mb_strtolower(rawurldecode($m[1]))), fn ($p) => $p !== '');
            parse_str($m[2] ?? '', $asked);
            $id .= implode('', array_map(fn ($p) => '/' . rawurlencode($p), $path)) . (is_string($asked['id'] ?? null) ? '?id=' . rawurlencode($asked['id']) : '');
        }

        return strlen($id) <= 191 ? $id : substr($id, 0, 150) . '#' . substr(hash('sha256', $id), 0, 40);
    }

    /** الهويةُ للعين: `متجر.كويت`، أو `salla.sa/first-shop` حيث يُعرف الموقعُ بمساره */
    public static function shown(string $site): string
    {
        [$host, $path] = array_pad((array) preg_split('~(?=/)~', (string) strtok($site, '#'), 2), 2, '');

        return self::human((string) $host) . \Illuminate\Support\Str::limit(mb_scrub(rawurldecode((string) $path)), 60);
    }

    public static function of(?string $url): ?string
    {
        $host = self::ascii(self::raw((string) $url));

        return $host === null ? null : preg_replace('/^www\.(?=.+\.)/', '', $host);
    }

    /** المضيفُ كما كُتب، بأحرفٍ يقبلها الاتصال */
    public static function ascii(?string $host): ?string
    {
        $host = rtrim(trim((string) $host), '.');
        if ($host === '') return null;
        $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false || ! preg_match('/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])$/i', $ascii) ? null : strtolower($ascii);
    }

    /** العنوانُ نفسُه بنطاقٍ يفهمه الاتصال (`https://متجر.كويت/x` ⇒ `https://xn--…/x`). وما لا يُقرأ يعود كما كُتب */
    public static function dialable(string $url): string
    {
        if (! preg_match('~^([a-z][a-z0-9+.-]*://(?:[^/?#@]*@)?)([^/?#:@]+)(.*)$~isu', $url, $m)) return $url;
        $host = self::ascii($m[2]);

        return $host === null || $host === strtolower($m[2]) ? $url : $m[1] . $host . $m[3];
    }

    /** للعين: `متجر.كويت` لا `xn--…` */
    public static function human(string $host): string
    {
        $out = idn_to_utf8($host, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return $out === false ? $host : $out;
    }

    private static function raw(string $url): ?string
    {
        // `parse_url` لا تقرأ كلَّ مضيفٍ غيرِ لاتينيّ، فيُؤخذ ما بين المخطط والمسار كما هو
        if (! preg_match('~^(?:[a-z][a-z0-9+.-]*:)?(?://)?([^/?#]+)~iu', trim($url), $m)) return null;

        return (string) preg_replace('/:\d*$/', '', (string) preg_replace('/^.*@/u', '', $m[1]));
    }
}
