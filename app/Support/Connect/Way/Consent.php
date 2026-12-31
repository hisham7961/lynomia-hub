<?php

namespace App\Support\Connect\Way;

use App\Models\Connect\ConnectAccount;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * حقٌّ يُعطى على صفحة المزوّد نفسِه. يُرسَل الشخصُ إليها بكلمةٍ تصلح مرّةً ولعشر دقائق، ويعود بها إلى صفحةٍ واحدةٍ في
 * Hub. ولا يُنهيه إلا من بدأه وللحساب نفسِه، وما زاد على المطلوب لا يُحفظ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Consent.php
 */
final readonly class Consent
{
    /** الصفحةُ الواحدةُ التي يعود إليها كلُّ مزوّد. تُكتب عنده مرّة. */
    public const WAY_BACK = '/connect/back';

    private const MINUTES = 10;

    public function __construct(private Signing $signing, private Gate $gate) {}

    public static function wayBack(): string
    {
        return rtrim((string) config('app.url'), '/').self::WAY_BACK;
    }

    /** @return string عنوانُ صفحة المزوّد لهذا الحساب وهذا الشخص */
    public function begin(ConnectAccount $account, Manifest $manifest, User $by): string
    {
        $consent = self::of($manifest);
        $this->gate->mayGetARight($account);
        $words = $this->signing->words($account, $manifest);
        $client = $words['secret:'.$consent['client']] ?? throw new Refused(Refused::AUTHORITY_ENDED, 'no_right');
        // من آخرها وحده قيمتُها؛ وأوّلُها يقول عن أيِّ حسابٍ هي.
        $state = "{$account->company_id}.{$account->id}.".Str::random(48);
        $verifier = Str::random(96);
        Cache::put(self::key($state), Crypt::encryptString(implode('|', [$by->id, $account->id, $account->company_id, $verifier])), now()->addMinutes(self::MINUTES));

        // ما نقوله نحن يأتي أخيراً، فلا ثابتَ في بيانٍ يغيّر أين يعود ولا ما يُطلب.
        return $consent['address'].'?'.http_build_query([
            ...array_map(strval(...), (array) ($consent['words'] ?? [])),
            'response_type' => 'code',
            (string) ($consent['client_as'] ?? 'client_id') => $client,
            'redirect_uri' => self::wayBack(),
            'scope' => implode((string) ($consent['between'] ?? ' '), [...$manifest->auth['reads'], ...(array) ($consent['harmless'] ?? [])]),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  ?string  $code  null حيث قال الشخصُ «لا» عند المزوّد
     * @return array{told: array<string, string>, scopes: list<string>|null, lasts: ?int}
     */
    public function end(ConnectAccount $account, Manifest $manifest, User $by, string $state, ?string $code): array
    {
        $consent = self::of($manifest);
        $this->gate->mayGetARight($account);
        // تُؤخذ قبل أيِّ حكم: محاولةٌ ثانيةٌ بالكلمة نفسِها لا تجد شيئاً.
        $kept = Cache::pull(self::key($state));

        try {
            [$person, $about, $company, $verifier] = explode('|', is_string($kept) ? Crypt::decryptString($kept) : '|||');
        } catch (DecryptException) {
            [$person, $about, $company, $verifier] = ['', '', '', ''];
        }

        if ($verifier === '' || [$person, $about, $company] !== [(string) $by->id, (string) $account->id, (string) $account->company_id]) {
            throw new Refused(Refused::NOT_ASKED, 'consent_over');
        }

        if ($code === null || trim($code) === '') {
            throw new Refused(Refused::NOT_ALLOWED, 'consent_refused');
        }

        $got = $this->gate->exchange($account, $manifest, $consent['ask'], ['code' => trim($code), 'back' => self::wayBack(), 'verifier' => $verifier, ...$this->signing->words($account, $manifest)], (array) $consent['gives']);

        if (Rights::beyond($manifest, $got['scopes']) !== []) {
            throw new Refused(Refused::NOT_ALLOWED, 'more_than_asked');
        }

        return $got;
    }

    /** @return array<string, mixed> */
    private static function of(Manifest $manifest): array
    {
        return is_array($manifest->auth['consent'] ?? null) ? $manifest->auth['consent'] : throw new Refused(Refused::NOT_ASKED, 'no_consent');
    }

    private static function key(string $state): string
    {
        return 'connect:consent:'.hash('sha256', $state);
    }
}
