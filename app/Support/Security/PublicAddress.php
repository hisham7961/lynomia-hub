<?php

namespace App\Support\Security;

/**
 * **أهذا عنوانٌ من الإنترنت المفتوح؟** — القائمةُ الواحدةُ لما ليس عامّاً.
 *
 * الأصل: Lynomia Premier — `backend/app/Domain/Support/PublicAddress.php` (منقولٌ بإذن المالك؛
 * نُقل الحُكمُ وحدَه، والتثبيتُ هنا `hub_resolve_pin`).
 *
 * رايتا PHP (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`) تُجيزان ما يقود إلى الداخل:
 * `100.100.100.200` (بياناتُ سحابةِ علي بابا) و`168.63.129.16` (خادمُ أزور الداخليّ)
 * و`192.0.0.1` و`198.18.0.1`، وعنواناً داخليّاً مكتوباً داخل IPv6.
 *
 * **IPv4** يُرفض بالنطاق. و**IPv6** مرفوضٌ أصلاً: لا يُقبل إلّا ما وُزِّع للإنترنت (`2000::/3`)
 * عدا الأنفاقِ والتوثيقِ والبروتوكولات. وIPv6 الذي يحمل IPv4 يُحكَم عليه بما تبلغه حزمُه.
 *
 * ولا يَحُلّ اسماً ولا يعرف أحداً: مَن معه اسمٌ يحلّه مرّةً، ويحكم على كلِّ جوابٍ هنا، ويثبّت عليه.
 */
final class PublicAddress
{
    /** @var array<string, string> النطاق ⇒ ما هو */
    private const NOT_PUBLIC_V4 = [
        '0.0.0.0/8' => 'هذه الشبكة',
        '10.0.0.0/8' => 'شبكة خاصة',
        '100.64.0.0/10' => 'مشتركٌ عند مزوّد، وتستعمله شبكاتٌ خاصة مثل Tailscale',
        '127.0.0.0/8' => 'الجهاز نفسه',
        '168.63.129.16/32' => 'خادمُ سحابةٍ لأجهزتها',
        '169.254.0.0/16' => 'link-local',
        '172.16.0.0/12' => 'شبكة خاصة',
        '192.0.0.0/24' => 'مخصَّصٌ للبروتوكولات',
        '192.0.2.0/24' => 'للتوثيق',
        '192.88.99.0/24' => 'مُرحِّل 6to4',
        '192.168.0.0/16' => 'شبكة خاصة',
        '198.18.0.0/15' => 'لقياس الأداء',
        '198.51.100.0/24' => 'للتوثيق',
        '203.0.113.0/24' => 'للتوثيق',
        '224.0.0.0/3' => 'بثٌّ جماعيّ أو محجوز',
    ];

    /** @var array<string, string> ما يُسمّى كي يقول الردُّ ماذا لقي — وما عداه يرفضه `GLOBAL_V6` */
    private const NOT_PUBLIC_V6 = [
        '::1/128' => 'الجهاز نفسه',
        '::/128' => 'بلا عنوان',
        '100::/64' => 'للإسقاط',
        '64:ff9b:1::/48' => 'ترجمةٌ محليّة إلى IPv4',
        '2001::/32' => 'نفق Teredo',
        '2001::/23' => 'مخصَّصٌ للبروتوكولات',
        '2001:db8::/32' => 'للتوثيق',
        '2002::/16' => 'نفق 6to4',
        '3fff::/20' => 'للتوثيق',
        'fc00::/7' => 'شبكة خاصة',
        'fe80::/10' => 'link-local',
        'fec0::/10' => 'شبكة خاصة',
        'ff00::/8' => 'بثٌّ جماعيّ',
    ];

    private const GLOBAL_V6 = '2000::/3';

    /**
     * بادئاتُ IPv6 آخرُ أربعةِ بايتاتٍ فيها هي عنوانُ IPv4 الذي تبلغه الحزمة: المُطابَقة،
     * والمُترجَمة، وبادئةُ NAT64 المعروفة، والمتوافقةُ القديمةُ التي ما زالت تُقرأ.
     */
    private const CARRIES_V4 = ['::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96', '::/96'];

    public static function is(string $address): bool
    {
        return self::whyNot($address) === null;
    }

    /** لِمَ ليس العنوانُ عامّاً — أو `null` حين يكون عامّاً */
    public static function whyNot(string $address): ?string
    {
        $plain = self::plain($address);
        if ($plain === null) return 'ليس عنواناً';

        $isV4 = ! str_contains($plain, ':');
        foreach ($isV4 ? self::NOT_PUBLIC_V4 : self::NOT_PUBLIC_V6 as $range => $why) {
            if (self::isWithin($plain, $range)) return $why;
        }
        if ($isV4) return null;
        if (! self::isWithin($plain, self::GLOBAL_V6)) return 'غيرُ موزَّعٍ للإنترنت';

        // طرفُ النفق يسمّي عنوانَ IPv4 في نصفِه الثاني، تحت أيِّ بادئة
        $tunnelled = self::tunnelledV4($plain);

        return $tunnelled === null ? null : self::whyNot($tunnelled);
    }

    /** الكتابةُ الواحدةُ للعنوان أو `null`: IPv4 بأرقامه الأربعة ولو وصل داخل IPv6، وIPv6 بأقصرِ صوره */
    public static function plain(string $address): ?string
    {
        $address = trim($address, " \t[]");
        if (filter_var($address, FILTER_VALIDATE_IP) === false) return null;

        $packed = inet_pton($address);
        if ($packed === false) return null;

        // `::` و`::1` داخل `::/96` حساباً، وليسا كتابةً لـ0.0.0.0 و0.0.0.1
        if (strlen($packed) === 16 && $packed !== str_repeat("\0", 16) && $packed !== str_repeat("\0", 15) . "\x01") {
            foreach (self::CARRIES_V4 as $prefix) {
                if (self::packedIsWithin($packed, $prefix)) return (string) inet_ntop(substr($packed, 12));
            }
        }

        return (string) inet_ntop($packed);
    }

    /** أيقع العنوانُ في نطاقٍ مكتوبٍ `10.0.0.0/8` أو `fd00::/8`؟ */
    public static function isWithin(string $address, string $range): bool
    {
        $packed = @inet_pton(trim($address, '[]'));

        return $packed !== false && self::packedIsWithin($packed, $range);
    }

    /** ISATAP: ‏`0000:5efe` أو `0200:5efe` ثم عنوانُ IPv4، أيّاً كانت الشبكةُ قبله */
    private static function tunnelledV4(string $address): ?string
    {
        $packed = (string) inet_pton($address);

        return in_array(substr($packed, 8, 4), ["\x00\x00\x5e\xfe", "\x02\x00\x5e\xfe"], true)
            ? (string) inet_ntop(substr($packed, 12))
            : null;
    }

    private static function packedIsWithin(string $packed, string $range): bool
    {
        [$base, $bits] = explode('/', $range) + [1 => ''];
        $base = @inet_pton($base);
        if ($base === false || strlen($base) !== strlen($packed) || ! ctype_digit($bits) || (int) $bits > strlen($base) * 8) {
            return false;
        }

        $bytes = intdiv((int) $bits, 8);
        $rest = (int) $bits % 8;
        if (substr($packed, 0, $bytes) !== substr($base, 0, $bytes)) return false;

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return $rest === 0 || (ord($packed[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }
}
