<?php

namespace App\Support\Sources\Odoo;

use App\Support\Ops\Odoo;
use App\Support\Security\PublicAddress;

/**
 * **أين يُسمح لعميل أودو أن يتّصل؟** — الحارسُ الواحدُ للنظام (`hub_outbound_ok`) يحكم، وفوقه إذنُ هذا الاتصال
 * وحدَه لوجهةٍ خاصة ({@see PrivateRoute}). لا يسأل عن الإذن غيرُ عميل أودو: الخطّافاتُ والمراقبةُ والبوّابةُ تمرّ
 * بالحارس كما هو.
 *
 * والعنوانُ الذي يُعاد هو الذي حُكم عليه، ويُثبَّت الاتصالُ عليه: لا يُسأل DNS مرّةً ثانية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/{OdooHostGuard,PrivateNetwork/NeverReached}.php
 */
final class OdooAddress
{
    /** ما تقول به السحابةُ لخوادمها أسرارَها: لا يفتحه إذنٌ ولا مفتاحُ إعداد */
    private const CLOUD = ['169.254.0.0/16', '168.63.129.16/32', '100.100.100.200/32', '192.0.0.192/32', 'fe80::/10', 'fd00:ec2::/32', 'fd20:ce::254/128', 'fd00:c1::a9fe:a9fe/128'];

    /** ‏6to4 وTeredo وNAT64 المحليّ: عنوانُ IPv4 مغلَّفٌ في IPv6 بغير البادئات التي يفكّها `PublicAddress::plain` */
    private const TUNNELS = ['2002::/16', '2001::/32', '64:ff9b:1::/48'];

    private const NO_HANDSHAKE = 'لم يكتمل الاتصالُ المشفَّر بخادم أودو — تحقق من المنفذ ومن أن الخادم يعمل بـhttps';

    /**
     * الطريقُ إلى الوجهة لهذا الاتصال الآن. ويُسأل قبل كلِّ نداء: رابطٌ قائمٌ من قبل هذه القواعد يُرفض هنا.
     *
     * @param  string  $url  رابطُ الاتصال كما حُفظ، بلا مسار النداء
     * @return array{ok: bool, why: string, ip: ?string, verify: string|bool} `verify`: ما تُفحص به الشهادة — `true` للجهات المعروفة، أو ملفُّ شهادةٍ لهذا الاتصال. ولا يكون `false` أبداً
     */
    public static function way(string $connectionId, string $url): array
    {
        $no = fn (string $why) => ['ok' => false, 'why' => $why, 'ip' => null, 'verify' => true];
        if (($why = self::malformed($url)) !== null) return $no($why);
        $gate = hub_outbound_ok($url) + ['verify' => true];
        if ((string) config('hub.outbound', 'on') === 'off') return $gate;

        // إذنُ هذه الوجهة بعينها يحكم وحدَه: ما تبدّل عمّا أُذن به يُرفض ولو صار عامّاً، والطلبُ المعلَّق يُرفض حتى يُجاب.
        // ولا يتخطّى الطلبَ إلا `monitor.allow_private`، وهو ما يجيز بلا عنوان
        $route = PrivateRoute::about($connectionId, $url);
        $byTheSwitch = $gate['ok'] && $gate['ip'] === null;
        if ($route !== null && ($route->allowed_at !== null || ! $byTheSwitch)) return PrivateRoute::judge($route);
        // خادمٌ داخل شبكةٍ خاصة: يُدلّ على إذنه الضيّق لا على المفتاح الذي يفتح كلَّ وجهة
        if (! $gate['ok']) return PrivateRoute::whyNotAsk($url) === null ? ['why' => PrivateRoute::MAY_ASK] + $gate : $gate;
        if ($gate['ip'] !== null) return $gate;

        // `monitor.allow_private` مفتوح: الحارسُ أجاز بلا تحليل. ويبقى ما لا يفتحه شيء، وما لم يُعرف عنوانُه لم يُفحص
        $host = (string) parse_url(trim($url), PHP_URL_HOST);
        $ips = self::resolve($host);
        if ($ips === []) return $no('تعذّر تحليل اسم المضيف: ' . $host);
        foreach ($ips as $ip) if (($why = self::never($ip)) !== null) return $no($why);

        return ['ip' => $ips[0]] + $gate;
    }

    /** عنوانُ النداء من أجزاء رابط الاتصال المحلَّلة، لا بلصق النصّين: ما بعد `?` أو `#` يبتلع الطريقةَ المطلوبة فيُنفَّذ ما قبله */
    public static function at(string $url, string $path): string
    {
        $p = parse_url(trim($url)) ?: [];

        return strtolower((string) ($p['scheme'] ?? '')) . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . rtrim((string) ($p['path'] ?? ''), '/') . $path;
    }

    /** ما لا يكون في رابط خادمٍ أيّاً كانت وجهتُه، أو null. يُسأل قبل كلِّ شيءٍ عند الحفظ، وعند كلِّ نداء */
    public static function malformed(string $url): ?string
    {
        $url = trim($url);
        $p = parse_url($url);

        return match (true) {
            ! is_array($p) || ($p['host'] ?? '') === '' || ($p['port'] ?? 1) === 0 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1 => 'ليس رابطاً صالحاً',
            isset($p['user']) || isset($p['pass']) => 'فيه اسمُ مستخدمٍ أو كلمةُ مرور. احذفهما منه، فالرابطُ يظهر في الشاشات والسجلّ',
            strpbrk($url, '?#%') !== false => 'فيه ما ليس من عنوان الخادم (علامةُ ? أو # أو %). اكتب العنوانَ وحدَه، مثل https://odoo.example.com',
            default => null,
        };
    }

    /**
     * لماذا لا يُحفظ هذا الرابطُ عنواناً لهذا الاتصال؟ null = يُحفظ.
     *
     * يُسأل عند الإنشاء وعند تبدّل العنوان وحدَهما: القائمُ يبقى يعمل، ويُنبَّه عليه في شاشته وفي مركز الأمن.
     *
     * @param  string  $was  عنوانُه الآن، وفارغٌ للجديد
     */
    public static function whyNotSave(string $connectionId, string $url, string $was = ''): ?string
    {
        if ($was !== '' && self::same($url, $was)) return null;
        if (($why = self::malformed($url)) !== null) return 'رُفض الرابط: ' . $why;

        return PrivateRoute::about($connectionId, $url) !== null ? null : self::refusal($url);
    }

    /** @param  bool  $private  قال المالكُ إن الخادم داخل شبكةٍ خاصة: يُحفظ العنوان، ولا يُنادى حتى يأذن بوجهته */
    public static function refusal(string $url, bool $private = false): ?string
    {
        if (($why = self::malformed($url)) !== null) return 'رُفض الرابط: ' . $why;
        $p = (array) parse_url(trim($url));

        $gate = hub_outbound_ok($url);
        if ((string) config('hub.outbound', 'on') === 'off') return $gate['ok'] ? null : 'رُفض الرابط: ' . $gate['why'];
        $ips = self::resolve((string) $p['host']);
        foreach ($ips as $ip) if (($why = self::never($ip)) !== null) return 'رُفض الرابط: ' . $why;
        $inside = $ips !== [] && array_filter($ips, PublicAddress::is(...)) === [];

        if (! $gate['ok']) {
            $why = $inside ? PrivateRoute::whyNotAsk($url) : null;
            if ($private && $inside && $why === null) return null;

            return 'رُفض الرابط: ' . match (true) {
                ! $inside => $gate['why'],
                $why !== null => $why,
                default => 'يؤدّي إلى عنوانٍ داخليٍّ أو محجوز (' . $ips[0] . '). إن كان خادمَك فعلّم «الخادم داخل شبكةٍ خاصة» ثم ائذن بوجهته',
            };
        }
        if (strtolower((string) ($p['scheme'] ?? '')) === 'http' && ! $inside && ! ($ips === [] && Odoo::clearKeyWarning($url) === null)) {
            return 'رُفض الرابط: http:// بلا تشفيرٍ إلى خادمٍ على الإنترنت يُخرج المفتاحَ واسمَ المستخدم مكشوفَين. فعّل https على الخادم واكتب الرابطَ به';
        }

        return null;
    }

    /**
     * تحذيرُ المفتاح المكشوف لاتصالٍ بعينه، أو null. وجهتُه الخاصةُ مثبَّتةٌ على عناوينها: ليست على الإنترنت ولو كان
     * اسمُها كأسمائه (`….ts.net`).
     */
    public static function inClear(string $connectionId, ?string $url): ?string
    {
        $warning = Odoo::clearKeyWarning($url);
        if ($warning === null) return null;
        $route = PrivateRoute::about($connectionId, (string) $url);

        return $route === null || $route->allowed_at === null && setting('monitor.allow_private') ? $warning : null;
    }

    /** يؤدّي إلى داخل شبكةٍ خاصة؟ لمن يسأل: أيلزمه إذن؟ */
    public static function leadsInside(string $url): bool
    {
        $ips = self::resolve((string) parse_url(trim($url), PHP_URL_HOST));

        return $ips !== [] && array_filter($ips, PublicAddress::is(...)) === [];
    }

    /** العنوانُ نفسُه؟ حالةُ الأحرف والشرطةُ الأخيرة والمنفذُ الضمنيّ ليست تبديلاً، وكلُّ فرقٍ سواها تبديل */
    public static function same(string $a, string $b): bool
    {
        $of = function (string $u): array {
            $p = parse_url(trim($u)) ?: [];

            return [self::origin($u), rtrim((string) ($p['path'] ?? ''), '/'), $p['user'] ?? null, $p['pass'] ?? null, $p['query'] ?? null, $p['fragment'] ?? null];
        };

        return rtrim(trim($a), '/') === rtrim(trim($b), '/') || self::origin($a) !== null && $of($a) === $of($b);
    }

    /** @return array{scheme: string, host: string, port: int}|null */
    public static function origin(string $url): ?array
    {
        $p = parse_url(trim($url));
        $scheme = is_array($p) ? strtolower((string) ($p['scheme'] ?? '')) : '';
        if (! is_array($p) || ! in_array($scheme, ['http', 'https'], true) || ($p['host'] ?? '') === '') return null;

        return ['scheme' => $scheme, 'host' => strtolower($p['host']), 'port' => (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80))];
    }

    /** الرابطُ كما يُعرض: بلا اسمِ مستخدمٍ وكلمةِ مرورٍ إن كُتبا فيه قديماً */
    public static function shown(?string $url): string
    {
        return (string) preg_replace('#^(\s*[a-z][a-z0-9+.\-]*://)[^/@?\#]*@#i', '$1…@', (string) $url);
    }

    /** الرابطُ في سجلّ التدقيق، وقارئُه قد لا يكون المالك: ما ليس عامّاً لا يُكتب، ولا بصمتُه (عناوينُ الشبكة الخاصة تُخمَّن) */
    public static function audited(string $url): string
    {
        $ips = (string) config('hub.outbound', 'on') === 'off' ? [] : self::resolve((string) parse_url(trim($url), PHP_URL_HOST));

        return $ips !== [] && array_filter($ips, fn (string $ip) => ! PublicAddress::is($ip)) === [] ? self::shown($url) : 'عنوانٌ غيرُ عامّ، يُقرأ في شاشة خوادم أودو';
    }

    /** كلُّ ما يؤدّي إليه المضيف بالكتابة الواحدة، وبالمُحلِّل نفسِه الذي يسأله الحارس. واسمٌ بلا IPv4 يُسأل عن IPv6: يبلغه الاتصال @return list<string> */
    public static function resolve(string $host): array
    {
        $bare = trim($host, '[]');
        $ask = app()->bound('hub.dns') ? app('hub.dns') : fn (string $h) => @gethostbynamel($h) ?: array_column(@dns_get_record($h, DNS_AAAA) ?: [], 'ipv6');
        $ips = filter_var($bare, FILTER_VALIDATE_IP) ? [$bare] : ($ask($host) ?: []);

        return array_values(array_unique(array_filter(array_map(fn ($ip) => PublicAddress::plain((string) $ip), $ips))));
    }

    /** لماذا لا يُنادى هذا العنوانُ أيّاً كان من أذن به؟ null = ليس عنوانَ سحابةٍ ولا نفقاً قد يخفيه */
    public static function never(string $ip): ?string
    {
        foreach (self::CLOUD as $range) if (PublicAddress::isWithin($ip, $range)) return $ip . ' عنوانُ خدمات السحابة لأجهزتها، ولا يُفتح بأيِّ إذن';
        foreach (self::TUNNELS as $range) if (PublicAddress::isWithin($ip, $range)) return $ip . ' نفقٌ إلى عنوانٍ آخر، ولا يُفتح بأيِّ إذن';
        // ‏ISATAP: ‏`0000:5efe` أو `0200:5efe` ثم عنوانُ IPv4، أيّاً كانت الشبكةُ قبله
        $isatap = preg_match('/^.{8}[\x00\x02]\x00\x5E\xFE/s', (string) @inet_pton($ip)) === 1;

        return $isatap ? self::never((string) inet_ntop(substr((string) inet_pton($ip), 12))) : null;
    }

    /** سببُ فشل الاتصال المشفَّر من رسالة cURL، أو null حين ليس هو. وعندها لم يُرسل المفتاح: المصافحةُ قبل الطلب */
    public static function whyTlsFailed(string $message): ?string
    {
        if (preg_match('/cURL error (\d+)/', $message, $m) !== 1) return null;
        $refused = 'شهادةُ خادم أودو لم تُقبل: غيرُ موثوقةٍ، أو لاسمٍ آخر، أو انتهت. لم يُرسل المفتاح';

        return match ((int) $m[1]) {
            51, 60, 77, 83, 90, 91 => $refused,
            // سلطةٌ بالاسم نفسه ومفتاحٍ آخر يسقط توقيعُها في المصافحة، فيقول cURL ‏35 لا 60
            35 => preg_match('/(rsa|ec|ecdsa|x509[a-z ]*) routines|certificate|signature/i', $message) === 1 ? $refused : self::NO_HANDSHAKE,
            58, 59, 66, 80, 82 => self::NO_HANDSHAKE,
            default => null,
        };
    }
}
