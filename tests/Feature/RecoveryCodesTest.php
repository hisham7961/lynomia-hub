<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Security\RecoveryCodes;
use App\Support\Security\SecurityPosture;
use App\Support\Security\StepUp;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **رموزُ الاسترداد** (D-003): من فقد هاتفَه يدخل برمزٍ حفظه، مرّةً واحدة. كان مالكٌ وحيدٌ فقد هاتفَه
 * مقفولاً خارج النظام: لا أحدَ يعلوه ليفكَّ تحقّقَه، ولا بابَ آخر.
 */
class RecoveryCodesTest extends TestCase
{
    use InteractsWithMobileAuth;

    private string $secret = '';

    /** يفعّل التحقّقَ من بابه ويعيد الرموزَ كما ظهرت على الشاشة */
    private function enable(User $u): array
    {
        $this->actingAs($u)->post('/profile/2fa/start')->assertRedirect();
        $this->secret = (string) session('2fa:pending');
        $this->actingAs($u)->post('/profile/2fa/confirm', ['code' => Totp::code($this->secret)])->assertRedirect('/profile/2fa/codes');

        return $this->seenOnce($u);
    }

    /** تُعرض مرّةً: لا في الجلسة صريحةً، ولا بعد تحديث الصفحة */
    private function seenOnce(User $u): array
    {
        $waiting = serialize(session()->all());
        $html = (string) $this->actingAs($u)->get('/profile/2fa/codes')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $codes = $this->shown($html);
        foreach ($codes as $c) $this->assertStringNotContainsString(str_replace('-', '', $c), str_replace('-', '', $waiting));
        $this->actingAs($u)->get('/profile/2fa/codes')->assertRedirect(route('profile.edit'));

        return $codes;
    }

    private function shown(string $html): array
    {
        preg_match_all('/\b[2-9A-HJKMNP-Z]{5}-[2-9A-HJKMNP-Z]{5}\b/', (string) preg_replace('/<[^>]+>/', ' ', $html), $m);

        return array_values(array_unique($m[0]));
    }

    private function password(User $u): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post('/login', ['email' => $u->email, 'password' => 'Secret!2026x'])->assertRedirect(route('login.otp'));
    }

    private function person(): User
    {
        return User::create(['name' => 'صاحب الهاتف', 'email' => 'rc' . uniqid() . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $this->owner->role_id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    public function test_تظهر_مرّةً_واحدةً_وتُحفظ_مجزّأة(): void
    {
        $this->seedCore();
        $u = $this->person();
        $codes = $this->enable($u);

        $this->assertCount(RecoveryCodes::COUNT, $codes);
        $this->assertSame(RecoveryCodes::COUNT, RecoveryCodes::left($u->fresh()));
        $stored = (string) DB::table('users')->where('id', $u->id)->value('recovery_codes');
        $trail = (string) json_encode(AuditEntry::query()->orderBy('id')->get()->toArray(), JSON_UNESCAPED_UNICODE);
        $again = (string) $this->actingAs($u)->get('/profile')->assertOk()->getContent();
        foreach ($codes as $c) {
            foreach ([$c, str_replace('-', '', $c)] as $as) {
                $this->assertStringNotContainsString($as, $stored);
                $this->assertStringNotContainsString($as, $trail);
                $this->assertStringNotContainsString($as, $again);
            }
        }
        $this->assertStringContainsString('بقي لك 8 رموز', $again);
    }

    public function test_يدخل_به_مرّةً_ثم_لا_يُقبل(): void
    {
        $this->seedCore();
        $u = $this->person();
        [$code] = $this->enable($u);

        $this->password($u);
        // كما يكتبه الناس: بأحرفٍ صغيرةٍ ومسافةٍ بدل الشرطة
        $this->post('/login/otp', ['recovery' => ' ' . strtolower(str_replace('-', ' ', $code)) . ' '])->assertRedirect();
        $this->assertAuthenticatedAs($u);
        $this->assertSame(7, RecoveryCodes::left($u->fresh()));
        $this->assertSame(1, AuditEntry::where('action', RecoveryCodes::AUDIT_USED)->where('record_id', $u->id)->count());
        $this->assertStringContainsString('بقي لك 7 رموز', (string) HubNotification::where('user_id', $u->id)->where('kind', 'security')->orderByDesc('created_at')->orderByDesc('id')->value('text'));

        $this->password($u);
        $this->post('/login/otp', ['recovery' => $code])->assertRedirect()->assertSessionHasErrors('recovery');
        $this->assertGuest();
        $this->assertSame(1, (int) $u->fresh()->failed_attempts);
        $this->assertSame(1, AuditEntry::where('action', 'فشل رمز التحقق')->count());
    }

    public function test_رمزُ_غيره_لا_يفتح_له_والقفلُ_يسري_عليه(): void
    {
        $this->seedCore();
        [$a, $b] = [$this->person(), $this->person()];
        [$codeA] = $this->enable($a);
        [$codeB] = $this->enable($b);

        $this->password($a);
        $this->post('/login/otp', ['recovery' => $codeB])->assertSessionHasErrors('recovery');
        $this->assertGuest();
        $this->assertSame(8, RecoveryCodes::left($b->fresh()));

        $a->forceFill(['locked_until' => now()->addMinutes(5)])->saveQuietly();
        $this->post('/login/otp', ['recovery' => $codeA])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame(8, RecoveryCodes::left($a->fresh()), 'حسابٌ مقفلٌ استهلك رمزاً');
    }

    public function test_طلبان_برمزٍ_واحدٍ_ينجح_أحدهما_ولا_يعود_رمزٌ_مستعمل(): void
    {
        $this->seedCore();
        $u = $this->person();
        [$one, $two] = $this->enable($u);
        [$first, $second] = [User::find($u->id), User::find($u->id)];   // قرآ القائمةَ معاً

        $this->assertTrue(RecoveryCodes::spend($first, $one));
        $this->assertFalse(RecoveryCodes::spend($second, $one));
        $this->assertTrue(RecoveryCodes::spend($second, $two));
        $this->assertSame(6, RecoveryCodes::left($u->fresh()));
        $this->assertFalse(RecoveryCodes::spend($u->fresh(), $one), 'حفظُ الثاني أعاد رمزاً استعمله الأول');
    }

    public function test_من_فقد_هاتفَه_يطفئ_التحقّقَ_برمزٍ_ويعيد_تفعيله(): void
    {
        $this->seedCore();
        $u = $this->person();
        [$code] = $this->enable($u);

        $this->actingAs($u)->post('/profile/2fa/disable', ['code' => 'AAAAA-AAAAA'])->assertSessionHasErrors('code');
        $this->assertTrue($u->fresh()->totp_enabled);
        $this->actingAs($u)->post('/profile/2fa/disable', ['code' => $code])->assertRedirect(route('profile.edit'));
        $this->assertFalse($u->fresh()->totp_enabled);
        $this->assertNull(DB::table('users')->where('id', $u->id)->value('recovery_codes'), 'رموزُ جهازٍ قديمٍ بقيت بعد إطفائه');
        $this->assertCount(8, $this->enable($u->fresh()));
    }

    public function test_إصدارُ_قائمةٍ_جديدةٍ_برمز_التطبيق_وحده_ويُبطل_القديمة(): void
    {
        $this->seedCore();
        $u = $this->person();
        [$old] = $this->enable($u);

        $this->actingAs($u)->post('/profile/2fa/codes', ['code' => $old])->assertSessionHasErrors('codes_code');
        $this->travel(2)->minutes();
        $this->actingAs($u)->post('/profile/2fa/codes', ['code' => Totp::code($this->secret)])->assertRedirect('/profile/2fa/codes');
        $new = $this->seenOnce($u);
        $this->assertCount(8, $new);
        $this->assertNotContains($old, $new);
        $this->assertFalse(RecoveryCodes::spend($u->fresh(), $old));
        $this->assertSame(2, AuditEntry::where('action', RecoveryCodes::AUDIT_ISSUED)->where('record_id', $u->id)->count());
    }

    public function test_فكُّ_التحقّق_من_الإدارة_يمحو_الرموز_ولا_يؤكّد_بها_فعلٌ_حسّاس(): void
    {
        $this->seedCore();
        $u = $this->person();
        [$code] = $this->enable($u);
        $this->assertFalse(StepUp::verify($u->fresh(), $code), 'رمزُ الاسترداد للدخول لا لتأكيد الأفعال الحسّاسة');
        $this->assertSame(8, RecoveryCodes::left($u->fresh()));

        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])
            ->post(route('users.twofa.off', $u))->assertRedirect();
        $this->assertFalse($u->fresh()->totp_enabled);
        $this->assertNull(DB::table('users')->where('id', $u->id)->value('recovery_codes'));
    }

    public function test_حسابٌ_فعّل_التحقّقَ_قبل_هذه_النسخة_يُدعى_إلى_إصدارها(): void
    {
        $this->seedCore();
        $u = $this->person();
        $u->forceFill(['totp_secret_cipher' => $this->secret = Totp::secret(), 'totp_enabled' => true])->save();

        $this->actingAs($u)->get('/profile')->assertOk()->assertSee('ليس لديك رموز استرداد');
        $this->password($u);
        $this->get('/login/otp')->assertOk()->assertDontSee('name="recovery"', false);
        $this->post('/login/otp', ['recovery' => 'AAAAA-AAAAA'])->assertSessionHasErrors('recovery');
        $this->assertGuest();

        $row = collect(SecurityPosture::checks())->firstWhere('key', 'recovery_codes');
        $this->assertSame('wn', $row['tone']);
        $this->assertStringContainsString('مالك', $row['fix']);
    }

    public function test_الجوال_يقبله_في_الخانة_نفسها_ويُعلنه(): void
    {
        $this->seedCore();
        $u = $this->person();
        $body = ['email' => $u->email, 'password' => 'Secret!2026x', 'installation_uuid' => 'install-rc-0001', 'platform' => 'android'];

        $u->forceFill(['totp_secret_cipher' => $this->secret = Totp::secret(), 'totp_enabled' => true])->save();
        $this->assertSame(['totp'], $this->postJson('/api/mobile/v1/auth/login', $body)->assertStatus(401)->json('details.methods'));

        [$code] = RecoveryCodes::issue($u->fresh());
        $ch = $this->postJson('/api/mobile/v1/auth/login', $body)->assertStatus(401);
        $this->assertSame(['totp', 'recovery'], $ch->json('details.methods'));
        $this->postJson('/api/mobile/v1/auth/mfa/verify', ['challenge_id' => $ch->json('details.challenge_id'), 'code' => 'AAAAA-AAAAA'])
            ->assertStatus(401)->assertJsonPath('details.methods', ['totp', 'recovery']);
        $this->postJson('/api/mobile/v1/auth/mfa/verify', ['challenge_id' => $ch->json('details.challenge_id'), 'code' => $code])->assertOk();
        $this->assertSame(7, RecoveryCodes::left($u->fresh()));

        $again = $this->postJson('/api/mobile/v1/auth/login', $body)->assertStatus(401);
        $this->postJson('/api/mobile/v1/auth/mfa/verify', ['challenge_id' => $again->json('details.challenge_id'), 'code' => $code])->assertStatus(401);
    }

    public function test_رمزُ_التطبيق_يُقبل_بالأرقام_العربية(): void
    {
        $this->seedCore();
        $u = $this->person();
        $this->enable($u);
        $this->travel(2)->minutes();
        $this->password($u);
        $ar = strtr(Totp::code($this->secret), array_combine(range(0, 9), ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩']));
        $this->post('/login/otp', ['code' => $ar])->assertRedirect();
        $this->assertAuthenticatedAs($u);
    }
}
