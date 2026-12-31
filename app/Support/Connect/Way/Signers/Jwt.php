<?php

namespace App\Support\Connect\Way\Signers;

use App\Support\Connect\Contracts\Refused;

/**
 * دعوى قصيرةٌ تُوقَّع بمفتاحٍ لا يغادر هذا الخادم.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Signers/Jwt.php
 */
final class Jwt
{
    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $head
     */
    public static function make(string $algorithm, array $claims, string $key, array $head = []): string
    {
        $lasts = min(3_600, (int) ($claims['lasts'] ?? 600));
        unset($claims['lasts']);
        $now = now()->getTimestamp();
        $text = self::plain(json_encode(['alg' => $algorithm, 'typ' => 'JWT', ...$head], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
            .'.'.self::plain(json_encode([...$claims, 'iat' => $now, 'exp' => $now + $lasts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // حين يُلصق من ملفّ المزوّد تأتي نهاياتُ الأسطر علامتين أحياناً.
        $opened = @openssl_pkey_get_private(str_replace('\n', "\n", $key));
        $kind = $opened === false ? null : (openssl_pkey_get_details($opened)['type'] ?? null);

        if ($opened === false || $kind !== ($algorithm === 'ES256' ? OPENSSL_KEYTYPE_EC : OPENSSL_KEYTYPE_RSA) || ! openssl_sign($text, $signature, $opened, OPENSSL_ALGO_SHA256)) {
            throw new Refused(Refused::NOT_ASKED, 'key_unusable');
        }

        return $text.'.'.self::plain($algorithm === 'ES256' ? self::twoNumbers($signature) : $signature);
    }

    /** رقما المنحنى، كلٌّ منهما ٣٢ بايتاً، من الغلاف الذي يضعهما فيه openssl. */
    private static function twoNumbers(string $der): string
    {
        $at = 2 + (ord($der[1]) > 0x80 ? ord($der[1]) - 0x80 : 0);
        $both = '';

        foreach ([0, 1] as $_) {
            $long = ord($der[$at + 1]);
            $both .= str_pad(ltrim(substr($der, $at + 2, $long), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $long;
        }

        return $both;
    }

    private static function plain(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }
}
