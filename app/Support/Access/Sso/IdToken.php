<?php

namespace App\Support\Access\Sso;

/**
 * هويّةٌ موقّعةٌ من المزوّد: تُقرأ بعد أن يصحّ توقيعُها بمفتاحه، وأنها منه ولنا ولهذا الطلب ولم تنتهِ. وأيُّ خللٍ ردٌّ واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/FederatedToken.php
 */
final class IdToken
{
    /** RSA وحدَها. و`none` و`HS256` ليستا هنا: بالثانية يُوقَّع بالمفتاح المعلن */
    private const ALGORITHMS = ['RS256' => OPENSSL_ALGO_SHA256, 'RS384' => OPENSSL_ALGO_SHA384, 'RS512' => OPENSSL_ALGO_SHA512];

    private const SKEW = 60;

    private const LEAST_BITS = 2048;

    /** @return array{subject: string, email: ?string}|null */
    public static function read(string $token, string $nonce): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || strlen($token) > 16384) return null;
        [$head, $body, $sign] = [self::json($parts[0]), self::json($parts[1]), self::bytes($parts[2])];
        $algorithm = self::ALGORITHMS[is_string($head['alg'] ?? null) ? $head['alg'] : ''] ?? null;
        if ($head === null || $body === null || $sign === null || $algorithm === null || isset($head['crit'])) return null;
        $kid = is_string($head['kid'] ?? null) ? $head['kid'] : null;
        $signed = false;
        foreach (Provider::keys($kid) as $k) {
            if (($k['kty'] ?? null) !== 'RSA' || ($k['use'] ?? 'sig') !== 'sig' || ($kid !== null && ($k['kid'] ?? null) !== $kid)) continue;
            $key = self::key(is_string($k['n'] ?? null) ? $k['n'] : '', is_string($k['e'] ?? null) ? $k['e'] : '');
            if ($key !== null && openssl_verify($parts[0] . '.' . $parts[1], $sign, $key, $algorithm) === 1) {
                $signed = true;
                break;
            }
        }

        return $signed ? self::claims($body, $nonce) : null;
    }

    /** @param array<string, mixed> $b @return array{subject: string, email: ?string}|null */
    private static function claims(array $b, string $nonce): ?array
    {
        $now = now()->timestamp;
        $for = is_array($b['aud'] ?? null) ? $b['aud'] : [$b['aud'] ?? null];
        $mine = Provider::clientId();
        $subject = $b['sub'] ?? null;
        $ok = ($b['iss'] ?? null) === Provider::issuer()
            && in_array($mine, $for, true)
            && (count($for) === 1 || isset($b['azp'])) && ($b['azp'] ?? $mine) === $mine    // ولغيرنا معنا: فلنا أُصدرت
            && is_numeric($b['exp'] ?? null) && (int) $b['exp'] + self::SKEW > $now
            && is_numeric($b['iat'] ?? null) && (int) $b['iat'] - self::SKEW <= $now
            && (! isset($b['nbf']) || (is_numeric($b['nbf']) && (int) $b['nbf'] - self::SKEW <= $now))
            && $nonce !== '' && is_string($b['nonce'] ?? null) && hash_equals($nonce, $b['nonce'])
            && is_string($subject) && trim($subject) !== '' && strlen($subject) <= 255;

        return $ok ? ['subject' => $subject, 'email' => is_string($b['email'] ?? null) ? $b['email'] : null] : null;
    }

    /** مفتاحٌ عامٌّ من عدديه */
    private static function key(string $n, string $e): ?\OpenSSLAsymmetricKey
    {
        [$n, $e] = [self::bytes($n), self::bytes($e)];
        if ((string) $n === '' || (string) $e === '') return null;
        $pair = self::der(0x30, self::whole((string) $n) . self::whole((string) $e));
        $info = self::der(0x30, self::der(0x30, self::der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\x00") . self::der(0x03, "\x00" . $pair));
        $key = @openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n");
        if ($key === false || ((openssl_pkey_get_details($key) ?: [])['bits'] ?? 0) < self::LEAST_BITS) return null;

        return $key;
    }

    private static function whole(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) > 0x7F) $bytes = "\x00" . $bytes;

        return self::der(0x02, $bytes);
    }

    private static function der(int $tag, string $value): string
    {
        $n = strlen($value);
        if ($n < 0x80) return chr($tag) . chr($n) . $value;
        $size = ltrim(pack('N', $n), "\x00");

        return chr($tag) . chr(0x80 | strlen($size)) . $size . $value;
    }

    /** @return array<string, mixed>|null */
    private static function json(string $part): ?array
    {
        $v = json_decode((string) self::bytes($part), true, 8);

        return is_array($v) ? $v : null;
    }

    private static function bytes(string $v): ?string
    {
        $v = base64_decode(strtr($v, '-_', '+/') . str_repeat('=', (4 - strlen($v) % 4) % 4), true);

        return $v === false ? null : $v;
    }
}
