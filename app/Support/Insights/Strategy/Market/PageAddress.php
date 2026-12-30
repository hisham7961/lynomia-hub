<?php

namespace App\Support\Insights\Strategy\Market;

use App\Support\Platform\WebHost;

/**
 * عنوانُ صفحةٍ كتبه إنسانٌ لنراقبها: صفحةٌ عامةٌ بنطاقٍ معروف، بلا كلمة مرورٍ فيه ولا منفذ. و`key` تعرّفها مهما
 * اختلفت كتابتُها: بلا المخطط و`www` والشرطةِ الأخيرة وما يضيفه المسوّقون إلى الرابط.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Way/Address.php
 */
final readonly class PageAddress
{
    private const TRACKING = '/^(utm_|fbclid$|gclid$|msclkid$|mc_cid$|mc_eid$|igshid$)/i';

    private function __construct(public string $url, public string $host, public string $key)
    {
    }

    /** @return self|string نصٌّ = ما يُصلحه من كتبه */
    public static function of(string $typed): self|string
    {
        $typed = trim($typed);
        if (! preg_match('#^[a-z][a-z0-9+.-]*:#i', $typed) || preg_match('#^[^/:]+\.[^/:]+:\d#', $typed)) $typed = 'https://' . ltrim($typed, '/');
        if (! preg_match('~^(https?)://([^/?#]+)([^?#]*)(\?[^#]*)?~iu', $typed, $m)) return 'اكتب عنوانَ صفحةٍ يبدأ بـ https.';
        if (str_contains($m[2], '@')) return 'العنوانُ فيه اسمُ مستخدمٍ أو كلمةُ مرور. اكتب عنوانَ الصفحة العامة وحدَه.';
        if (preg_match('/:(?!443$|80$)\d*$/', $m[2])) return 'اكتب العنوانَ بلا رقم منفذ.';
        $host = WebHost::ascii((string) preg_replace('/:\d*$/', '', $m[2]));
        if ($host === null || ! str_contains($host, '.') || ! preg_match('/[a-z][a-z0-9-]*$/', $host)) return 'اكتب نطاقَ الصفحة، مثل example.com.';
        $path = ($m[3] === '' ? '/' : $m[3]);
        $query = array_values(array_filter(explode('&', ltrim($m[4] ?? '', '?')), fn ($p) => $p !== '' && ! preg_match(self::TRACKING, explode('=', $p)[0])));
        $url = strtolower($m[1]) . '://' . $host . self::encoded($path . ($query === [] ? '' : '?' . implode('&', $query)));
        $bare = (string) WebHost::of($url);

        return strlen($url) > 700 ? 'العنوانُ أطولُ مما نقبل.' : new self($url, $bare, hash('sha256', $bare . (rtrim(rawurldecode($path), '/') ?: '/') . '?' . rawurldecode(implode('&', $query))));
    }

    /** ما ليس لاتينيّاً في المسار يُكتب كما يطلبه المتصفح، وما كُتب كذلك يبقى */
    private static function encoded(string $s): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]+/', fn ($m) => rawurlencode($m[0]), $s);
    }
}
