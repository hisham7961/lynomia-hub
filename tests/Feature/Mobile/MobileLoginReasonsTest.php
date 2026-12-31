<?php

namespace Tests\Feature\Mobile;

use App\Models\MobileSession;
use App\Support\Mobile\MobileOpenApi;
use App\Support\Security\RecoveryCodes;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** `MFA_REQUIRED` كودٌ واحدٌ لثلاث حالات، وسببُه في `details.reason`: يُطلب الرمز، والرمزُ خاطئ، والتحدّي انتهى. ومن دخل برمز استردادٍ يعرف كم بقي له */
class MobileLoginReasonsTest extends TestCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec;

    private const VERIFY = '/api/mobile/v1/auth/mfa/verify';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->secret = $this->enableTotp($this->employee);
    }

    private function challenge(): string
    {
        $r = $this->mobileLoginRequest($this->employee->email)->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED')->assertJsonPath('details.reason', 'code_required');

        return $r->json('details.challenge_id');
    }

    private function verify(string $challenge, string $code): TestResponse
    {
        return $this->postJson(self::VERIFY, ['challenge_id' => $challenge, 'code' => $code]);
    }

    public function test_الرمزُ_الخاطئُ_غيرُ_التحدّي_المنتهي(): void
    {
        $id = $this->challenge();
        $this->verify($id, $this->wrongTotpCode($this->secret))->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED')->assertJsonPath('details.reason', 'code_invalid')->assertJsonPath('details.methods', ['totp']);

        $this->travel(6)->minutes();
        $gone = $this->verify($id, Totp::code($this->secret))->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED')->assertJsonPath('details.reason', 'challenge_expired');
        // ومعرّفٌ لم يكن قطّ يُردّ بالجواب نفسِه: لا يُعرف به أيُّ تحدٍّ كان
        $this->assertSame($this->bodyWithoutRequestId($gone), $this->bodyWithoutRequestId($this->verify('6f1d2b0e-0000-4000-8000-000000000000', '123456')));
        $this->assertSame(0, MobileSession::count());
        $this->assertSame(['code_required', 'code_invalid', 'challenge_expired'], array_keys(MobileOpenApi::spec()['x-auth-flow']['mfa']['reasons']));
    }

    public function test_والمستهلكُ_منتهٍ(): void
    {
        $id = $this->challenge();
        $this->verify($id, Totp::code($this->secret))->assertOk();
        $this->verify($id, Totp::code($this->secret))->assertStatus(401)->assertJsonPath('details.reason', 'challenge_expired');
    }

    public function test_من_دخل_برمز_استردادٍ_يعرف_كم_بقي_له(): void
    {
        $codes = RecoveryCodes::issue($this->employee->fresh());
        $r = $this->assertMatchesSpec('mobile.auth.mfa_verify', $this->verify($this->challenge(), $codes[0])->assertOk()->assertJsonPath('data.recovery_left', 7));
        $this->assertSame(7, RecoveryCodes::left($this->employee->fresh()));
        $this->assertTrue(DB::table('notifications_hub')->where('user_id', $this->employee->id)->where('text', 'like', '%بقي لك 7 رموز%')->exists(), 'والإشعارُ يقول العددَ نفسَه');

        foreach (array_slice($codes, 1, 6) as $n => $code) {
            $this->travel(1)->minutes();
            $this->verify($this->challenge(), $code)->assertOk()->assertJsonPath('data.recovery_left', 6 - $n);
        }
        $this->travel(1)->minutes();
        // وآخرُها صفرٌ لا `null`: لم يبق له شيء
        $this->verify($this->challenge(), $codes[7])->assertOk()->assertJsonPath('data.recovery_left', 0);
        $this->assertSame(['totp'], $this->mobileLoginRequest($this->employee->email)->assertStatus(401)->json('details.methods'));
    }

    public function test_ومن_دخل_بغيره_لا_يُقال_له_عددٌ(): void
    {
        RecoveryCodes::issue($this->employee->fresh());
        $this->assertMatchesSpec('mobile.auth.mfa_verify', $this->verify($this->challenge(), Totp::code($this->secret))->assertOk()->assertJsonPath('data.recovery_left', null));
        $this->assertMatchesSpec('mobile.auth.login', $this->mobileLoginRequest($this->owner->email)->assertOk()->assertJsonPath('data.recovery_left', null));
    }

    public function test_رسائلُ_الرفض_بالعربية(): void
    {
        $h = $this->bearer($this->mobileLogin($this->owner)['access_token']);
        $long = str_repeat('س', 300);
        $says = [];
        foreach ([
            $this->postJson('/api/mobile/v1/auth/login', []),
            $this->postJson('/api/mobile/v1/auth/login', ['email' => 'x', 'password' => ['x'], 'installation_uuid' => 'x', 'platform' => 'x', 'device_model' => $long, 'os_version' => $long, 'app_version' => $long, 'app_build' => $long, 'locale' => $long, 'tz' => $long, 'push_capable' => 'x']),
            $this->postJson(self::VERIFY, []),
            $this->postJson(self::VERIFY, ['challenge_id' => $long, 'code' => $long, 'app_version' => $long]),
            $this->postJson('/api/mobile/v1/auth/step-up', [], $h),
            $this->postJson('/api/mobile/v1/auth/step-up', ['purpose' => $long, 'credential' => $long], $h),
        ] as $r) {
            $r->assertStatus(422);
            $says = [...$says, $r->json('message'), ...collect($r->json('details'))->flatten()->all()];
        }
        $this->assertSame([], array_values(preg_grep('/[A-Za-z]{2,}/', $says)), implode("\n", $says));
        $this->assertGreaterThan(20, count($says));
    }
}
