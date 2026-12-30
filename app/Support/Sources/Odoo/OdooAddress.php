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
    private const CLOUD = ['169.254.0.0/16', '168.63.129.16/32', '100.100.100.200/32', '192.0.0.192/32', 'fe80::/10', 'fd00:ec2::/32', 'fd20:ce::254/128'];

    private const NO_HANDSHAKE = 'لم يكتمل الاتصالُ المشفَّر بخادم أودو — تحقق من المنفذ ومن أن الخادم يعمل بـhttps';

    /**
     * الطريقُ إلى الوجهة لهذا الاتصال الآن.
     *
     * @return array{ok: bool, why: string, ip: ?string, verify: string|bool} `verify`: ما تُفحص به الشهادة — `true` للجهات المعروفة، أو ملفُّ شهادةٍ لهذا الاتصال. ولا يكون `false` أبداً
     */
    public static function way(string $connectionId, string $url): array
    {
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

        // `monitor.allow_private` مفتوح: الحارسُ أجاز بلا تحليل. ويبقى ما لا يفتحه شيء
        $ips = self::resolve((string) parse_url($url, PHP_URL_HOST));
        foreach ($ips as $ip) {
            if (self::isOfACloud($ip)) return ['ok' => false, 'why' => self::cloud($ip), 'ip' => null, 'verify' => true];
        }

        return ['ip' => $ips[0] ?? null] + $gate;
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

        return PrivateRoute::about($connectionId, $url) !== null ? null : self::refusal($url);
    }

    /** @param  bool  $private  قال المالكُ إن الخادم داخل شبكةٍ خاصة: يُحفظ العنوان، ولا يُنادى حتى يأذن بوجهته */
    public static function refusal(string $url, bool $private = false): ?string
    {
        $p = parse_url(trim($url));
        if (! is_array($p) || ($p['host'] ?? '') === '') return 'رُفض الرابط: ليس رابطاً صالحاً';
        if (isset($p['user']) || isset($p['pass'])) return 'رُفض الرابط: فيه اسمُ مستخدمٍ أو كلمةُ مرور. احذفهما منه، فالرابطُ يظهر في الشاشات والسجلّ';

        $gate = hub_outbound_ok($url);
        if ((string) config('hub.outbound', 'on') === 'off') return $gate['ok'] ? null : 'رُفض الرابط: ' . $gate['why'];
        $ips = self::resolve((string) $p['host']);
        foreach ($ips as $ip) if (self::isOfACloud($ip)) return 'رُفض الرابط: ' . self::cloud($ip);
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

    /** العنوانُ نفسُه؟ حالةُ الأحرف والشرطةُ الأخيرة والمنفذُ الضمنيّ ليست تبديلاً */
    public static function same(string $a, string $b): bool
    {
        $of = fn (string $u) => [self::origin($u), rtrim((string) parse_url(trim($u), PHP_URL_PATH), '/'), parse_url(trim($u), PHP_URL_USER)];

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

    /** كلُّ ما يؤدّي إليه المضيف بالكتابة الواحدة، وبالمُحلِّل نفسِه الذي يسأله الحارس @return list<string> */
    public static function resolve(string $host): array
    {
        $bare = trim($host, '[]');
        $ask = app()->bound('hub.dns') ? app('hub.dns') : fn (string $h) => @gethostbynamel($h);
        $ips = filter_var($bare, FILTER_VALIDATE_IP) ? [$bare] : ($ask($host) ?: []);

        return array_values(array_unique(array_filter(array_map(fn ($ip) => PublicAddress::plain((string) $ip), $ips))));
    }

    public static function isOfACloud(string $ip): bool
    {
        foreach (self::CLOUD as $range) if (PublicAddress::isWithin($ip, $range)) return true;

        return false;
    }

    public static function cloud(string $ip): string
    {
        return $ip . ' عنوانُ خدمات السحابة لأجهزتها، ولا يُفتح بأيِّ إذن';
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
