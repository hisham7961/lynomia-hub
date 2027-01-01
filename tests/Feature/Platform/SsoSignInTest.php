<?php

namespace Tests\Feature\Platform;

use App\Models\SsoIdentity;
use App\Models\User;
use App\Support\Access\Sso\Provider;
use App\Support\Access\Sso\SsoLinks;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\Settings;
use App\Support\Security\Totp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** D-002: الدخولُ بحسابٍ عند مزوّد. مفتاحُه يُصنع هنا، ولا مزوّدَ حقيقياً ولا شبكة. */
class SsoSignInTest extends TestCase
{
    private const AT = 'https://id.example.test';

    private \OpenSSLAsymmetricKey $key;

    /** @var array<string, mixed> ما يخالف به المزوّدُ في الهويّة القادمة */
    private array $claims = [];

    /** @var array<string, mixed> */
    private array $head = [];

    private ?string $token = null;

    /** @var array<string, mixed> */
    private array $about = [];

    private string $kid = 'k1';

    /** @var array<string, string> ما أُرسل إلى المزوّد */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-01 09:00:00');
        $this->seedCore();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);   // يدخل في الدقيقة أكثرَ ممّا يدخل إنسان
        $this->key = $this->make();
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        foreach (['on' => '1', 'name' => 'مزوّدنا', 'issuer' => self::AT, 'client_id' => 'hub-app'] as $k => $v) $this->hubSetting('auth.oidc_' . $k, $v);
        Settings::put('auth.oidc_secret', 'the-client-secret', 'cli');
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => match ($r->url()) {
            self::AT . '/.well-known/openid-configuration' => Http::response($this->about + ['issuer' => self::AT, 'authorization_endpoint' => self::AT . '/auth', 'token_endpoint' => self::AT . '/token', 'jwks_uri' => self::AT . '/keys']),
            self::AT . '/keys' => Http::response(['keys' => [$this->jwk($this->key, $this->kid)]]),
            self::AT . '/token' => Http::response(['id_token' => $this->token ?? $this->sign()]),
            default => Http::response('', 404),
        });
    }

    private function make(int $bits = 2048): \OpenSSLAsymmetricKey
    {
        $k = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($k);

        return $k;
    }

    private static function b64(string $v): string
    {
        return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    }

    /** @return array<string, string> */
    private function jwk(\OpenSSLAsymmetricKey $k, string $kid): array
    {
        $rsa = openssl_pkey_get_details($k)['rsa'];

        return ['kty' => 'RSA', 'use' => 'sig', 'kid' => $kid, 'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])];
    }

    private function sign(?\OpenSSLAsymmetricKey $with = null): string
    {
        $body = array_filter($this->claims + ['iss' => self::AT, 'aud' => 'hub-app', 'sub' => 'person-1', 'iat' => now()->timestamp, 'exp' => now()->timestamp + 300,
            'nonce' => $this->asked['nonce'] ?? '', 'email' => 'person@example.test', 'email_verified' => true], fn ($v) => $v !== null);
        $in = self::b64((string) json_encode($this->head + ['alg' => 'RS256', 'kid' => $this->kid])) . '.' . self::b64((string) json_encode($body));
        openssl_sign($in, $sign, $with ?? $this->key, OPENSSL_ALGO_SHA256);

        return $in . '.' . self::b64($sign);
    }

    /** يحفظ ما حمله المتصفّح إلى المزوّد */
    private function away(TestResponse $r): TestResponse
    {
        $to = (string) $r->headers->get('Location');
        $this->assertStringStartsWith(self::AT . '/auth?', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->asked = $q;

        return $r;
    }

    /** @param array<string, string> $with */
    private function return(array $with = []): TestResponse
    {
        return $this->get(route('login.sso.back', $with + ['code' => 'a-code', 'state' => $this->asked['state'] ?? '']));
    }

    private function enter(): TestResponse
    {
        $this->out();
        $this->away($this->post(route('login.sso')));

        return $this->return();
    }

    private function out(): void
    {
        auth()->logout();
        $this->flushSession();
    }

    private function linked(User $u, string $subject = 'person-1'): SsoIdentity
    {
        return SsoIdentity::create(['user_id' => $u->id, 'issuer' => self::AT, 'subject_hash' => SsoIdentity::mark(self::AT, $subject)]);
    }

    public function test_it_is_off_until_the_owner_fills_it_in(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('الدخول عبر مزوّدنا');
        foreach (['auth.oidc_on' => '0', 'auth.oidc_secret' => '', 'auth.oidc_issuer' => '', 'auth.oidc_client_id' => ''] as $k => $v) {
            $was = setting($k);
            Settings::put($k, $v, 'cli');
            $this->get(route('login'))->assertOk()->assertDontSee('الدخول عبر');
            $this->post(route('login.sso'))->assertNotFound();
            $this->get(route('login.sso.back', ['code' => 'x', 'state' => 'x']))->assertNotFound();
            $this->actingAs($this->owner)->identityConfirmed()->post(route('mysec.sso.link'))->assertNotFound();
            $this->get(route('mysec.index'))->assertOk()->assertDontSee('الدخول بحسابٍ خارجي');
            $this->out();
            Settings::put($k, $was, 'cli');
        }
        Http::assertNothingSent();
        $this->assertStringStartsWith('enc:', (string) json_decode((string) DB::table('settings')->where('key', 'auth.oidc_secret')->value('value'), true));

        $m = require database_path('migrations/2027_01_08_000205_create_sso_identities_table.php');
        $m->down();
        SchemaCache::flush();
        $this->get(route('login'))->assertOk()->assertDontSee('الدخول عبر');
        $this->actingAs($this->owner)->get(route('mysec.index'))->assertOk();
        $m->up();
        SchemaCache::flush();
    }

    public function test_a_person_links_from_inside_and_then_signs_in(): void
    {
        $this->actingAs($this->viewer)->post(route('mysec.sso.link'))->assertRedirectContains('stepup');   // بلا تأكيد هويّة لا يُربط
        $this->assertSame([], $this->asked);
        $this->identityConfirmed();
        $this->away($this->post(route('mysec.sso.link')));
        $this->assertSame(['S256', 'code', 'hub-app'], [$this->asked['code_challenge_method'], $this->asked['response_type'], $this->asked['client_id']]);
        $this->return()->assertRedirect(route('mysec.index'))->assertSessionHas('ok');
        $row = SsoIdentity::query()->orderBy('id')->firstOrFail();
        $this->assertSame([$this->viewer->id, 'pe…@example.test'], [$row->user_id, $row->hint]);
        $this->assertDatabaseHas('audits', ['action' => SsoLinks::LINKED, 'record_id' => $this->viewer->id]);
        $this->assertDatabaseHas('notifications_hub', ['user_id' => $this->viewer->id, 'kind' => 'security']);
        $this->get(route('mysec.index'))->assertOk()->assertSee('pe…@example.test');

        $this->enter()->assertRedirect(hub_home_url($this->viewer));
        $this->assertAuthenticatedAs($this->viewer);
        // والرمزُ يُبدَّل بسرّ التطبيق ودليلِ من طلبه، ولا يظهر السرُّ في رابط
        Http::assertSent(fn (Request $r) => $r->url() === self::AT . '/token' && $r->hasHeader('Authorization', 'Basic ' . base64_encode('hub-app:the-client-secret'))
            && rtrim(strtr(base64_encode(hash('sha256', (string) $r['code_verifier'], true)), '+/', '-_'), '=') === $this->asked['code_challenge']);
        $this->assertStringNotContainsString('the-client-secret', implode(' ', $this->asked));

        // يفكّه فلا يدخل به. ولا يفكّ غيرُه له
        $this->actingAs($this->owner)->delete(route('mysec.sso.unlink', $row->id))->assertNotFound();
        $this->actingAs($this->viewer)->delete(route('mysec.sso.unlink', $row->id))->assertSessionHas('ok');
        $this->enter()->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_an_unknown_person_gets_no_account_and_the_address_is_never_matched(): void
    {
        $n = User::withTrashed()->count();
        $this->claims = ['email' => $this->owner->email, 'email_verified' => true];
        $this->enter()->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame([$n, 0], [User::withTrashed()->count(), SsoIdentity::query()->count()]);
        $this->assertDatabaseHas('audits', ['action' => SsoLinks::REFUSED]);
        // والمعرّفُ يفرّق بين الحرفين، على MySQL أيضاً
        $this->linked($this->owner, 'Person-1');
        $this->enter()->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_every_flaw_in_the_token_shuts_the_door(): void
    {
        $this->linked($this->viewer);
        $now = now()->timestamp;
        $other = $this->make();
        $bad = [
            'لغيرنا' => ['aud' => 'another-app'], 'لنا ولغيرنا بلا صاحب' => ['aud' => ['hub-app', 'x']], 'وصاحبُها غيرُنا' => ['aud' => ['hub-app', 'x'], 'azp' => 'x'],
            'من غيره' => ['iss' => 'https://evil.example.test'], 'انتهت' => ['exp' => $now - 61], 'بلا انتهاء' => ['exp' => null], 'من الغد' => ['iat' => $now + 3600],
            'طلبٌ آخر' => ['nonce' => 'other'], 'بلا طلب' => ['nonce' => null], 'بلا صاحب' => ['sub' => ''], 'صاحبُها قائمة' => ['sub' => ['person-1']],
        ];
        foreach ($bad as $why => $claims) {
            $this->claims = $claims;
            $this->enter()->assertRedirect(route('login'));
            $this->assertGuest(null);
            $this->assertFalse(auth()->check(), $why);
        }
        $this->claims = [];
        $forged = [
            'مفتاحٌ آخر' => fn () => $this->sign($other),
            'بلا توقيع' => function () {
                $this->head = ['alg' => 'none'];
                $t = explode('.', $this->sign());

                return $t[0] . '.' . $t[1] . '.';
            },
            'موقّعةٌ بالمفتاح المعلن' => function () {
                $this->head = ['alg' => 'HS256'];
                $t = explode('.', $this->sign());

                return $t[0] . '.' . $t[1] . '.' . self::b64(hash_hmac('sha256', $t[0] . '.' . $t[1], openssl_pkey_get_details($this->key)['key'], true));
            },
            'بُدّل جسمُها' => function () {
                $t = explode('.', $this->sign());
                $this->claims = ['sub' => 'person-2'];

                return $t[0] . '.' . explode('.', $this->sign())[1] . '.' . $t[2];
            },
            'ليست هويّة' => fn () => 'x.y.z',
        ];
        $this->linked($this->owner, 'person-2');
        foreach ($forged as $why => $make) {
            [$this->claims, $this->head] = [[], []];
            $this->out();
            $this->away($this->post(route('login.sso')));
            $this->token = $make();
            $this->return()->assertRedirect(route('login'));
            $this->assertFalse(auth()->check(), $why);
        }
        // والصحيحةُ تدخل: ما رُدّ رُدّ لعيبه
        [$this->claims, $this->head, $this->token] = [['aud' => ['hub-app', 'x'], 'azp' => 'hub-app'], [], null];
        $this->enter();
        $this->assertAuthenticatedAs($this->viewer);
    }

    public function test_the_answer_belongs_to_the_browser_that_asked_and_once(): void
    {
        $this->linked($this->viewer);
        $this->away($this->post(route('login.sso')));
        $this->return(['state' => 'guess'])->assertRedirect(route('login'));
        $this->return()->assertRedirect(route('login'));   // والتخمينُ أنفق الطلب
        $this->assertGuest();
        $this->out();
        $this->return(['state' => ''])->assertRedirect(route('login'));
        // متصفّحٌ آخر يحمل جوابَ غيره
        $this->away($this->post(route('login.sso')));
        $this->out();
        $this->return()->assertRedirect(route('login'));
        $this->assertGuest();
        // وبعد عشر دقائق
        $this->away($this->post(route('login.sso')));
        $this->travel(11)->minutes();
        $this->return()->assertRedirect(route('login'));
        $this->assertGuest();
        Http::assertNotSent(fn (Request $r) => $r->url() === self::AT . '/token');
    }

    public function test_the_same_people_are_turned_away_as_with_the_password(): void
    {
        $this->linked($this->viewer);
        $is = fn (array $is) => $this->viewer->fresh()->forceFill($is)->saveQuietly();
        foreach ([['status' => User::STATUS_SUSPENDED], ['locked_until' => now()->addHour()], ['recovering_until' => now()->addHour()], ['expires_at' => '2026-05-01'], ['allowed_ips' => '10.9.9.9']] as $state) {
            $was = array_intersect_key($this->viewer->fresh()->getAttributes(), $state);
            $is($state);
            $this->enter()->assertRedirect(route('login'))->assertSessionHasErrors('email');
            $this->assertFalse(auth()->check(), (string) key($state));
            $is($was);
        }
        $this->hubSetting('security.lockdown', '1');
        // وفي قفل الطوارئ البابُ كلُّه مغلق، وكلمةُ المرور للمالك وحدَه
        $this->out();
        $this->post(route('login.sso'))->assertServiceUnavailable();
        $this->assertNotNull(SsoLinks::refusal($this->viewer->fresh(), '127.0.0.1'));
        $this->hubSetting('security.lockdown', '0');
        $this->viewer->fresh()->delete();
        $this->enter()->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_second_step_is_still_asked(): void
    {
        $this->linked($this->viewer);
        $secret = Totp::secret();
        $this->viewer->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => $secret])->saveQuietly();
        $this->enter()->assertRedirect(route('login.otp'));
        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->post(route('login.otp.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post(route('login.otp.verify'), ['code' => Totp::code($secret)])->assertRedirect();
        $this->assertAuthenticatedAs($this->viewer);
    }

    public function test_a_link_cannot_be_taken_or_slipped_in(): void
    {
        $this->linked($this->owner);
        // حسابٌ مربوطٌ بغيره لا يُنقل
        $this->actingAs($this->viewer)->identityConfirmed();
        $this->away($this->post(route('mysec.sso.link')));
        $this->return()->assertSessionHas('err');
        $this->assertSame([$this->owner->id], SsoIdentity::query()->orderBy('id')->pluck('user_id')->all());
        // وجوابُ ربطٍ بدأه حسابٌ لا يكمله حسابٌ آخر في المتصفّح نفسِه
        $this->claims = ['sub' => 'person-9'];
        $this->away($this->post(route('mysec.sso.link')));
        $this->actingAs($this->owner);
        $this->return()->assertSessionHas('err');
        $this->assertSame(1, SsoIdentity::query()->count());
        // وجوابُ دخولٍ لا يربط داخلاً
        $this->out();
        $this->away($this->post(route('login.sso')));
        $this->actingAs($this->viewer);
        $this->return()->assertRedirect(hub_home_url($this->viewer));
        $this->assertSame(1, SsoIdentity::query()->count());
        // ومن وضع غيرُه كلمتَه يبدّلها أوّلاً: وإلا ربط من يعرفها حسابَه هو، وبقي بعد تبديلها
        $this->viewer->forceFill(['password_set_by' => $this->owner->id])->saveQuietly();
        $this->actingAs($this->viewer->fresh())->identityConfirmed()->post(route('mysec.sso.link'))->assertSessionHas('err');
    }

    public function test_the_provider_is_reached_only_through_the_guard_and_is_who_it_says(): void
    {
        $gone = function (string $why): void {
            cache()->flush();
            $this->out();
            $this->post(route('login.sso'))->assertRedirect(route('login'));
            $this->assertSame([], $this->asked, $why);
        };
        $this->app->instance('hub.dns', fn (string $h) => ['169.254.169.254']);
        $gone('عنوانٌ داخلي');
        Http::assertNothingSent();
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        $this->about = ['issuer' => 'https://evil.example.test'];
        $gone('اسمُه غيرُه');
        $this->about = ['token_endpoint' => 'http://id.example.test/token'];
        $gone('بلا تعمية');
        $this->about = [];
        $this->hubSetting('auth.oidc_issuer', 'http://id.example.test');
        $gone('عنوانُه بلا تعمية');
    }

    public function test_the_keys_turn_and_a_weak_one_is_refused(): void
    {
        $this->linked($this->viewer);
        $this->enter();
        $this->assertAuthenticatedAs($this->viewer);
        [$this->key, $this->kid] = [$this->make(), 'k2'];   // دوّره المزوّدُ والقديمُ محفوظٌ عندنا
        $this->enter();
        $this->assertAuthenticatedAs($this->viewer);
        [$this->key, $this->kid] = [$this->make(1024), 'k3'];
        cache()->flush();
        $this->enter()->assertRedirect(route('login'));
        $this->assertGuest();
        // ومعرّفُ مفتاحٍ مختلَقٌ لا يجعلنا نطرق المزوّدَ في كلِّ مرّة
        cache()->flush();
        $this->head = ['kid' => 'made-up'];
        $sent = fn () => Http::recorded(fn (Request $r) => $r->url() === self::AT . '/keys')->count();
        $this->enter();
        $n = $sent();
        $this->enter();
        $this->enter();
        $this->assertLessThanOrEqual($n + 1, $sent());
    }

    public function test_a_finished_recovery_ends_the_link(): void
    {
        $this->linked($this->viewer);
        $secret = Totp::secret();
        $this->viewer->forceFill(['totp_enabled' => true, 'recovering_until' => now()->addHour()])->saveQuietly();
        $r = \App\Models\AccountRecovery::create(['user_id' => $this->viewer->id, 'state' => 'approved', 'email' => $this->viewer->email, 'reason' => 'س', 'checked' => 'س',
            'secret' => $secret, 'works_at' => now()->subMinute(), 'stands_until' => now()->addHour(), 'link_hash' => hash('sha256', 'x')]);
        $this->viewer->forceFill(['password' => 'Secret!2026x'])->saveQuietly();
        $this->assertNull(\App\Support\Access\Recovery\Recoveries::finish($r, 'Secret!2026x', Totp::code($secret)));
        $this->assertCount(0, SsoLinks::of($this->viewer));
        $this->assertSame(self::AT, Provider::issuer());
    }

    /** من يدخل الحسابَ غيرُ صاحبه (كتب بريدَه أو أرسل رابطَه) لا يترك فيه باباً له، ومن بدّل كلمتَه من داخله يربط */
    public function test_nobody_else_who_may_enter_the_account_can_link_it(): void
    {
        $this->viewer->forceFill(['email_set_by' => $this->owner->id, 'email_settled_at' => null])->saveQuietly();
        $this->actingAs($this->viewer->fresh())->identityConfirmed()->post(route('mysec.sso.link'))->assertSessionHas('err');
        $this->viewer->fresh()->choosePassword('Another!2026x', inside: true)->save();
        $this->actingAs($this->viewer->fresh())->identityConfirmed();
        $this->away($this->post(route('mysec.sso.link')));
        $this->return()->assertSessionHas('ok');
    }

    /** كلمةٌ وضعها غيرُه، أو جاءت من رابط الاستعادة: يُغلق معها كلُّ ما فُتح قبلها. وما بدّله من داخله لا يمسّه */
    public function test_a_password_set_from_outside_ends_the_link(): void
    {
        $live = fn () => SsoLinks::of($this->viewer->fresh())->count();
        $this->linked($this->viewer);
        $this->actingAs($this->viewer->fresh());
        $this->viewer->fresh()->choosePassword('Another!2026x', inside: true)->save();
        $this->assertSame(1, $live());
        $this->out();
        \Illuminate\Support\Facades\Auth::attempt(['email' => $this->viewer->email, 'password' => 'Another!2026x']);
        $this->assertSame(1, $live());
        $this->out();
        $this->viewer->fresh()->choosePassword('Third!2026xyz')->save();
        $this->assertSame(0, $live());
        $this->enter()->assertRedirect(route('login'));

        $this->linked($this->owner, 'person-3');
        $this->linked($this->employee, 'person-4');
        $this->actingAs($this->owner);
        $this->employee->fresh()->forceFill(['password' => 'Fourth!2026xy'])->save();
        $this->assertSame([1, 0], [SsoLinks::of($this->owner)->count(), SsoLinks::of($this->employee)->count()]);
        $this->assertDatabaseHas('audits', ['action' => SsoLinks::UNLINKED, 'record_id' => $this->employee->id]);
    }

    public function test_a_refused_entry_is_not_written_as_a_use(): void
    {
        $row = $this->linked($this->viewer);
        $this->viewer->forceFill(['status' => User::STATUS_SUSPENDED])->saveQuietly();
        $this->enter();
        $this->assertNull($row->fresh()->last_used_at);
        $this->viewer->forceFill(['status' => User::STATUS_ACTIVE])->saveQuietly();
        $this->enter();
        $this->assertNotNull($row->fresh()->last_used_at);
    }
}
