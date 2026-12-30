<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooPrivateRoute;
use App\Models\User;
use App\Support\Security\PublicAddress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * **إذنٌ لاتصال أودو واحدٍ أن يبلغ خادماً داخل شبكةٍ خاصة** — مضيفٌ ومنفذٌ وعناوينُ بعينها.
 *
 * `monitor.allow_private` يفتح كلَّ الوجهات لكلِّ ما يتّصل. وهذا يفتح واحدةً لاتصالٍ واحد، ولا يسأل عنه إلا
 * عميلُ أودو ({@see OdooAddress::way()}). والسؤالُ من الصفّ كما هو الآن: ما أُغلق يُرفض في الطلب التالي.
 *
 * ولا يتعلّم الإذنُ شيئاً: اسمٌ صار يؤدّي إلى عنوانٍ آخر — ولو خاصّاً أو عامّاً — يُرفض حتى يأذن المالكُ من جديد.
 * وعنوانُ هذا الخادم نفسِه، وما تقول به السحابةُ لخوادمها، ومنافذُ القواعد والإدارة: لا يفتحها إذن.
 *
 * والشهادةُ لهذه الوجهة وحدَها: سلطةُ الشركة، أو شهادةُ الخادم بعينه. والتحقّقُ منها لا يُعطَّل أبداً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/PrivateNetwork/{PrivateDestinations,PrivateNetwork,NeverReached,TrustedCertificate}.php
 */
final class PrivateRoute
{
    /** ما ترقّم منه الشركةُ شبكتَها، ومنها `100.64.0.0/10` لـTailscale. وما عداها ليس خادماً يُؤذن به */
    private const OWN_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7'];

    /** قواعدُ بياناتٍ وطوابيرُ وإدارةٌ عن بُعد وتحكّمٌ بالآلات: أودو موقعُ ويب، وليس على واحدٍ منها */
    private const MANAGEMENT_PORTS = [
        21, 22, 23, 25, 53, 110, 111, 135, 139, 143, 161, 389, 445, 465, 514, 587, 623, 636, 873, 902, 993, 995, 1433, 1521, 2049, 2181, 2375, 2376, 2377, 2379, 2380,
        3000, 3260, 3306, 3310, 3389, 4000, 4243, 5000, 5432, 5601, 5672, 5900, 5985, 5986, 6379, 6443, 8006, 8086, 8200, 8291, 8500, 9000, 9042, 9090, 9092,
        9100, 9200, 9300, 9443, 10000, 10250, 10255, 11211, 15672, 27017,
    ];

    public const WAITING = 'الخادمُ داخل شبكةٍ خاصة، وينتظر إذنَ المالك لهذه الوجهة من شاشة خوادم أودو';

    /** سببُ إغلاق ما كان مأذوناً به في نسخةٍ استُعيدت. يُعرض في البطاقة */
    public const FROM_BACKUP = 'كان مأذوناً به في نسخةٍ استُعيدت، ولم يكن مفتوحاً على هذا الخادم قبلها، فلم تفتحه الاستعادة.';

    /** داخل شبكةٍ خاصة ولم يُسأل عنه بعد */
    public const MAY_ASK = 'الخادمُ داخل شبكةٍ خاصة. يأذن المالكُ بوجهته لهذا الاتصال وحدَه من شاشة خوادم أودو: يعدّل الاتصالَ ويعلّم «الخادمُ داخل شبكةٍ خاصة»';

    private const CERTIFICATE = '/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/';

    private const MOST_CERTIFICATES = 5;

    /** أكثرُ ما يراجعه المالكُ بعينه لاسمٍ واحد */
    private const MOST_ADDRESSES = 8;

    public static function of(string $connectionId): ?OdooPrivateRoute
    {
        return hub_has_col('odoo_private_routes', 'connection_id') ? OdooPrivateRoute::query()->where('connection_id', $connectionId)->first() : null;
    }

    /** كلُّها للشاشة: معرّفُ الاتصال ⇒ طلبُه أو إذنُه @return Collection<string, OdooPrivateRoute> */
    public static function all(): Collection
    {
        return hub_has_col('odoo_private_routes', 'connection_id') ? OdooPrivateRoute::query()->with('allower')->orderBy('id')->get()->toBase()->keyBy('connection_id') : new Collection();
    }

    /** طلبُ هذا الاتصال أو إذنُه **لهذا الرابط بعينه** (المخطَّط والمضيف والمنفذ) */
    public static function about(string $connectionId, string $url): ?OdooPrivateRoute
    {
        $route = self::of($connectionId);
        $to = OdooAddress::origin($url);

        return $route !== null && $to !== null && $to === ['scheme' => $route->scheme, 'host' => $route->host, 'port' => $route->port] ? $route : null;
    }

    /** @return array{ok: bool, why: string, ip: ?string, verify: string|bool} */
    public static function judge(OdooPrivateRoute $route): array
    {
        $no = fn (string $why) => ['ok' => false, 'why' => $why, 'ip' => null, 'verify' => true];
        if ($route->allowed_at === null) return $no(self::WAITING);

        $ips = OdooAddress::resolve($route->host);
        if ($ips === []) return $no('تعذّر تحليل اسم المضيف: ' . $route->host);
        foreach ($ips as $ip) {
            if (! in_array($ip, $route->addressList(), true)) return $no('صار ' . $route->host . ' يؤدّي إلى ' . $ip . '، والإذنُ لـ' . implode('، ', $route->addressList()) . ' وحدَه');
            if (($why = self::whyNever($ip, $route->port)) !== null) return $no($why);
        }
        $file = self::certificateFile($route);

        return $file === null ? $no('تعذّر تجهيزُ شهادة هذه الوجهة على الخادم') : ['ok' => true, 'why' => '', 'ip' => $ips[0], 'verify' => $file];
    }

    /** لماذا لا يُطلب إذنٌ لهذا الرابط؟ null = يُطلب */
    public static function whyNotAsk(string $url): ?string
    {
        $to = OdooAddress::origin($url);
        if (($why = OdooAddress::malformed($url)) !== null || $to === null) return $why ?? 'ليس رابطاً صالحاً';
        if (! hub_has_col('odoo_private_routes', 'connection_id')) return 'لم تُشغَّل هجرةُ هذه الميزة بعد';

        return self::whyNotThese(OdooAddress::resolve($to['host']), $to['host'], $to['port']);
    }

    /** @param list<string> $ips ما أدّى إليه الاسمُ الآن */
    private static function whyNotThese(array $ips, string $host, int $port): ?string
    {
        if ($ips === []) return 'تعذّر تحليل اسم المضيف: ' . $host;
        if (count($ips) > self::MOST_ADDRESSES) return $host . ' يؤدّي إلى عناوينَ كثيرة (' . count($ips) . ')، ولا يُؤذن بأكثر من ' . self::MOST_ADDRESSES;
        foreach ($ips as $ip) if (($why = self::whyNever($ip, $port)) !== null) return $why;

        return null;
    }

    /** يسجّل الوجهةَ كما هي الآن **بلا إذن**: يراها المالكُ في البطاقة ثم يأذن بها */
    public static function ask(string $connectionId, string $url): OdooPrivateRoute
    {
        $to = OdooAddress::malformed($url) === null ? OdooAddress::origin($url) : null;
        if ($to === null) throw new \InvalidArgumentException('رابطٌ غيرُ صالح');
        self::drop($connectionId);

        return OdooPrivateRoute::query()->create($to + ['connection_id' => $connectionId, 'addresses' => self::pack(OdooAddress::resolve($to['host']))]);
    }

    /**
     * بصمةُ ما عُرض على المالك: يعيدها النموذجُ فلا يأذن بغير ما رآه.
     */
    public static function seen(OdooPrivateRoute $route): string
    {
        return hash('sha256', $route->id . '|' . $route->origin() . '|' . $route->addresses);
    }

    /**
     * يأذن بالوجهة كما عُرضت. وتُحلّ من جديد: تبدّلٌ بين العرض والإذن يُردّ ويُعرض الجديد.
     *
     * @return ?string سببُ الرفض، أو null إن أُذن
     */
    public static function allow(OdooPrivateRoute $route, string $seen, string $reason, ?string $certificate, User $by): ?string
    {
        if (! hash_equals(self::seen($route), $seen)) return 'تبدّلت الوجهةُ منذ عُرضت عليك — راجعها ثم أعد الإذن';
        $now = OdooAddress::resolve($route->host);
        if (($why = self::whyNotThese($now, $route->host, $route->port)) !== null) return $why;
        if (self::pack($now) !== $route->addresses) {
            $route->forceFill(['addresses' => self::pack($now), 'allowed_at' => null, 'allowed_by' => null, 'reason' => null])->save();

            return 'صار ' . $route->host . ' يؤدّي إلى ' . implode('، ', $now) . ' — راجع الوجهةَ ثم أعد الإذن';
        }
        $pem = null;
        if (trim((string) $certificate) !== '') {
            if ($route->scheme !== 'https') return 'الشهادةُ لا معنى لها مع http';
            [$pem, $wrong] = self::readCertificate((string) $certificate, $route->host);
            if ($wrong !== null) return $wrong;
        }
        $route->forceFill(['reason' => hub_fit(trim($reason), 300), 'allowed_by' => $by->id, 'allowed_at' => now(), 'certificate' => $pem,
            'fingerprint' => $pem === null ? null : self::fingerprint($pem)])->save();

        return null;
    }

    /** يُسقط الإذنَ حين يتبدّل عنوانُ الاتصال: العودةُ إلى العنوان الأوّل لا تُحييه */
    public static function dropUnless(string $connectionId, string $url): bool
    {
        return self::of($connectionId) !== null && self::about($connectionId, $url) === null && self::drop($connectionId);
    }

    /** يُسقط الإذنَ أو الطلب. والطلبُ التالي يُرفض */
    public static function drop(string $connectionId): bool
    {
        return hub_has_col('odoo_private_routes', 'connection_id') && OdooPrivateRoute::query()->where('connection_id', $connectionId)->delete() > 0;
    }

    /**
     * صفوفٌ تعود من نسخةٍ احتياطية. ما هو مفتوحٌ على هذا الخادم للوجهة نفسِها يبقى كما أُذن به هنا، وما سواه يعود
     * طلباً ينتظر المالك: فلا تفتحه نسخةٌ أقدمُ من إغلاقه، ولا ينتقل إلى شبكةٍ أخرى.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>> ما يُكتب منها
     */
    public static function returning(array $rows): array
    {
        $here = self::all();
        $write = [];
        foreach ($rows as $r) {
            $id = (string) $r['connection_id'];
            $mine = $here->get($id);
            if ($mine?->allowed_at !== null && [$mine->scheme, $mine->host, $mine->port] === [$r['scheme'], $r['host'], (int) $r['port']]) continue;
            self::drop($id);
            if (($r['allowed_at'] ?? null) !== null) {
                $why = self::FROM_BACKUP . (($r['certificate'] ?? null) === null ? '' : ' وكانت له شهادةٌ خاصة: الصقها من جديد.');
                $r = ['allowed_at' => null, 'allowed_by' => null, 'certificate' => null, 'fingerprint' => null, 'reason' => $why] + $r;
            }
            $write[] = $r;
        }

        return $write;
    }

    /** ما لا يفتحه إذنٌ، أيّاً كان من أعطاه */
    public static function whyNever(string $ip, int $port): ?string
    {
        $plain = PublicAddress::plain($ip);
        if ($plain === null) return 'ليس عنواناً';
        if (($why = OdooAddress::never($plain)) !== null) return $why;
        if (PublicAddress::isWithin($plain, '127.0.0.0/8') || $plain === '::1' || in_array($plain, self::thisServer(), true)) return $plain . ' عنوانُ هذا الخادم نفسِه، ولا يُفتح بأيِّ إذن';
        if (array_filter(self::OWN_NETWORKS, fn (string $range) => PublicAddress::isWithin($plain, $range)) === []) return $plain . ' ليس عنوانَ شبكةٍ خاصة (' . (PublicAddress::whyNot($plain) ?? 'عامّ') . ')';

        return in_array($port, self::MANAGEMENT_PORTS, true) ? 'المنفذُ ' . $port . ' لقاعدة بياناتٍ أو إدارة، لا لأودو' : null;
    }

    /** عناوينُ بطاقات الشبكة في هذا الخادم @return list<string> */
    private static function thisServer(): array
    {
        if (app()->bound('hub.own_addresses')) return (array) app('hub.own_addresses');
        $own = [];
        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $card) {
            foreach ($card['unicast'] ?? [] as $one) $own[] = PublicAddress::plain((string) ($one['address'] ?? ''));
        }

        return array_values(array_filter($own));
    }

    /** @param list<string> $ips */
    private static function pack(array $ips): string
    {
        sort($ips);

        return implode(',', $ips);
    }

    /* ───────────── الشهادة ───────────── */

    /**
     * ما لصقه المالك: سلطةُ الشركة، أو شهادةُ هذا الخادم وحدَها (فهي تثبيتٌ لها، لا يُقبل غيرُها).
     *
     * @return array{0: ?string, 1: ?string} الشهادةُ، وما يمنعها
     */
    public static function readCertificate(#[\SensitiveParameter] string $pasted, string $host): array
    {
        if (str_contains($pasted, 'PRIVATE KEY')) return [null, 'هذا مفتاحٌ خاصّ لا شهادة. لا يُلصق في أيِّ شاشة، والمطلوبُ الشهادةُ العامّة (CERTIFICATE)'];
        preg_match_all(self::CERTIFICATE, $pasted, $found);
        $blocks = array_map(fn (string $b) => str_replace("\r", '', $b), $found[0]);
        $read = array_map(fn (string $b) => @openssl_x509_parse($b), $blocks);
        if ($blocks === [] || count($blocks) > self::MOST_CERTIFICATES || in_array(false, $read, true)) return [null, 'لم تُقرأ الشهادة — الصقها كاملةً بصيغة PEM'];
        foreach ($read as $one) if ((int) $one['validTo_time_t'] < now()->getTimestamp()) return [null, 'الشهادةُ انتهت في ' . date('Y-m-d', (int) $one['validTo_time_t'])];

        $whole = implode("\n", $blocks) . "\n";
        $authorities = count(array_filter($read, fn (array $one) => str_contains((string) ($one['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')));
        if ($authorities === count($blocks)) return [$whole, null];
        if (count($blocks) > 1) return [null, 'هذه سلسلةُ شهادات: الصق شهادةَ سلطة الشركة وحدَها، أو شهادةَ هذا الخادم وحدَها'];

        return self::names($read[0], $host) ? [$whole, null] : [null, 'الشهادةُ لاسمٍ آخر غيرِ ' . $host];
    }

    /** بصمةُ SHA-256 للشهادة الأولى، ليقابلها المالكُ بما على خادمه */
    private static function fingerprint(string $pem): ?string
    {
        return openssl_x509_fingerprint($pem, 'sha256') ?: null;
    }

    /** @param array<string, mixed> $certificate */
    private static function names(array $certificate, string $host): bool
    {
        $alt = (string) ($certificate['extensions']['subjectAltName'] ?? '');
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            preg_match_all('/IP Address:([^,\s]+)/', $alt, $m);

            return in_array(PublicAddress::plain($bare), array_map(PublicAddress::plain(...), $m[1]), true);
        }
        preg_match_all('/DNS:([^,\s]+)/', $alt, $m);
        foreach (array_map('strtolower', $m[1]) as $name) {
            if ($name === $host || str_starts_with($name, '*.') && (explode('.', $host, 2)[1] ?? '') === substr($name, 2)) return true;
        }

        return false;
    }

    /** ملفُّ الشهادة لعميل HTTP، أو `true` حيث لا شهادةَ خاصة. null = تعذّرت كتابتُه، ولا يُتّصل بدونه */
    private static function certificateFile(OdooPrivateRoute $route): string|bool|null
    {
        if ($route->certificate === null) return true;
        $folder = storage_path('app/odoo-certificates');
        $file = $folder . '/' . hash('sha256', $route->certificate) . '.pem';
        if (! is_file($file) || file_get_contents($file) !== $route->certificate) {
            File::ensureDirectoryExists($folder, 0700);
            $new = $file . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($new, $route->certificate) === false || ! @rename($new, $file)) return null;
        }

        return $file;
    }
}
