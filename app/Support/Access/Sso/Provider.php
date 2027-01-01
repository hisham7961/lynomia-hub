<?php

namespace App\Support\Access\Sso;

use App\Support\Platform\PublicUrl;
use App\Support\Platform\SchemaCache;
use App\Support\Security\PublicRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * مزوّدُ الدخول الواحد: عنوانُه ومفتاحُه من الإعدادات، ونقاطُه ومفاتيحُ توقيعه من صفحته المعلنة. وكلُّ طلبٍ إليه عبر `PublicRequest`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/FederatedToken.php (جلبُ المفاتيح)
 */
final class Provider
{
    private const TTL = 3600;

    /** أكبرُ من أيِّ صفحةٍ صادقة */
    private const LARGEST = 262144;

    public static function on(): bool
    {
        return (string) setting('auth.oidc_on', '0') === '1' && self::issuer() !== '' && self::clientId() !== '' && self::secret() !== '' && SchemaCache::hasTable('sso_identities');
    }

    public static function name(): string
    {
        return trim((string) setting('auth.oidc_name', '')) ?: 'حساب الشركة';
    }

    public static function issuer(): string
    {
        return trim((string) setting('auth.oidc_issuer', ''));
    }

    public static function clientId(): string
    {
        return trim((string) setting('auth.oidc_client_id', ''));
    }

    private static function secret(): string
    {
        return trim((string) setting('auth.oidc_secret', ''));
    }

    public static function back(): string
    {
        return PublicUrl::route('login.sso.back');
    }

    /** إلى أين يُرسَل المتصفّح، أو null إن لم يجب المزوّد */
    public static function door(string $state, string $nonce, string $verifier): ?string
    {
        $to = self::about()['authorization_endpoint'] ?? null;
        if ($to === null) return null;

        return $to . (str_contains($to, '?') ? '&' : '?') . http_build_query(['response_type' => 'code', 'client_id' => self::clientId(), 'redirect_uri' => self::back(), 'scope' => 'openid email',
            'state' => $state, 'nonce' => $nonce, 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'], '', '&', PHP_QUERY_RFC3986);
    }

    /** يبدّل الرمزَ بهويّةٍ موقّعة، من الخادم إلى الخادم */
    public static function exchange(string $code, string $verifier): ?string
    {
        $about = self::about();
        if ($about === null) return null;
        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::back(), 'code_verifier' => $verifier];
        $ways = $about['ways'];
        $basic = $ways === [] || in_array('client_secret_basic', $ways, true);
        if (! $basic) $form += ['client_id' => self::clientId(), 'client_secret' => self::secret()];
        try {
            $ask = Http::withOptions(app(PublicRequest::class)->optionsFor($about['token_endpoint']))->timeout(8)->connectTimeout(4)->acceptJson()->asForm();
            if ($basic) $ask = $ask->withBasicAuth(rawurlencode(self::clientId()), rawurlencode(self::secret()));
            $res = $ask->post($about['token_endpoint'], $form);
        } catch (Throwable) {
            return null;
        }
        $token = $res->successful() && strlen($res->body()) <= self::LARGEST ? $res->json('id_token') : null;

        return is_string($token) ? $token : null;
    }

    /** مفاتيحُ توقيعه. ومفتاحٌ لا نعرفه يُجلب من جديدٍ مرّةً في الدقيقة: المزوّدُ يدوّرها @return list<array<string, mixed>> */
    public static function keys(?string $kid): array
    {
        $about = self::about();
        if ($about === null) return [];
        $slot = 'sso.keys.' . hash('sha256', $about['jwks_uri']);
        $held = Cache::get($slot);
        $known = is_array($held) && ($kid === null || in_array($kid, array_column($held, 'kid'), true));
        if (! $known && (! is_array($held) || Cache::add($slot . '.again', 1, 60))) {
            $new = self::read($about['jwks_uri'])['keys'] ?? null;
            if (is_array($new) && $new !== []) Cache::put($slot, $held = array_values(array_filter($new, 'is_array')), self::TTL);
        }

        return is_array($held) ? $held : [];
    }

    /** @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string, ways: list<string>}|null */
    private static function about(): ?array
    {
        $issuer = self::issuer();
        $slot = 'sso.about.' . hash('sha256', $issuer);
        if (is_array($held = Cache::get($slot))) return $held;
        $page = self::read(rtrim($issuer, '/') . '/.well-known/openid-configuration');
        // اسمُه في صفحته هو ما كتبه المالك حرفاً بحرف، وإلا فهي صفحةُ غيره
        if ($page === null || ($page['issuer'] ?? null) !== $issuer) return null;
        $out = ['ways' => array_values(array_filter((array) ($page['token_endpoint_auth_methods_supported'] ?? []), 'is_string'))];
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $k) {
            $at = $page[$k] ?? null;
            if (! is_string($at) || strtolower((string) parse_url($at, PHP_URL_SCHEME)) !== 'https' || str_contains($at, '#')) return null;
            $out[$k] = $at;
        }
        Cache::put($slot, $out, self::TTL);

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function read(string $url): ?array
    {
        try {
            $res = Http::withOptions(app(PublicRequest::class)->optionsFor($url))->timeout(6)->connectTimeout(4)->acceptJson()->get($url);
        } catch (Throwable) {
            return null;
        }
        $page = $res->successful() && strlen($res->body()) <= self::LARGEST ? $res->json() : null;

        return is_array($page) ? $page : null;
    }
}
