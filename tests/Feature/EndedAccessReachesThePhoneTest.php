<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\HubNotification;
use App\Models\MobileInstallation;
use App\Models\MobileSession;
use App\Models\OutboxMessage;
use App\Models\PushToken;
use App\Models\SessionLog;
use App\Models\User;
use App\Support\Collaboration\HeldMessage;
use App\Support\Mobile\MobileSessionService;
use App\Support\Push\PushProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\FakePushProvider;
use Tests\TestCase;

/**
 * **من أُنهي وصولُه يخرج هاتفُه أيضاً.**
 *
 * «إنهاء كل الجلسات» كُتب «للجهاز المفقود وللمغادر» ويقول «على كل الأجهزة»، وكان يُنهي جلساتِ الويب وحدَها: فالهاتفُ
 * الضائع يبقى داخلاً ويجدّد رمزَه، وإشعاراتُه تصله. وإيقافُ الحساب كان يترك إشعاراتِه تصل، وتعود جلساتُه حيّةً إن أُعيد تفعيله.
 */
class EndedAccessReachesThePhoneTest extends TestCase
{
    use InteractsWithMobileAuth;

    private FakePushProvider $sent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->sent = new FakePushProvider('deliver');
        app()->instance(PushProvider::class, $this->sent);
    }

    /** هاتفٌ داخلٌ بهذا الحساب ومسجَّلٌ للإشعارات @return array{access: string, refresh: string, session: string, install: string, push: PushToken} */
    private function phone(User $u, ?string $uuid = null): array
    {
        $in = $this->mobileLogin($u, $uuid);
        $push = PushToken::updateOrCreate(['provider' => 'fcm', 'token' => 'tok-' . $in['installation_id']], ['installation_id' => $in['installation_id'],
            'user_id' => $u->id, 'platform' => 'ios', 'revoked_at' => null, 'last_confirmed_at' => now()]);

        return ['access' => $in['access_token'], 'refresh' => $in['refresh_token'], 'session' => $in['session_id'], 'install' => $in['installation_id'], 'push' => $push];
    }

    private function web(User $u): SessionLog
    {
        return SessionLog::create(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'ip' => '10.9.9.9', 'device' => 'Mozilla/5.0 Chrome/120',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120', 'started_at' => now()->subHour(), 'last_seen_at' => now()->subMinute()]);
    }

    /** الهاتفُ خرج: لا يقرأ، ولا يجدّد رمزَه، ولا يصله إشعار */
    private function assertOut(array $phone, User $u, string $why): void
    {
        Auth::forgetGuards();
        $this->getJson('/api/mobile/v1/context', $this->bearer($phone['access']))->assertStatus(401);
        $this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $phone['refresh']])->assertStatus(401);
        $this->assertNotNull($phone['push']->fresh()->revoked_at, "{$why}: عنوانُ إشعاراته ما زال حيّاً");
        $this->assertSame(0, $this->pushes($u), "{$why}: وصله إشعار");
    }

    /** كم جهازاً وصله إشعارٌ جديد لهذا الشخص؟ */
    private function pushes(User $u): int
    {
        $before = count($this->sent->sent);
        HubNotification::create(['user_id' => $u->id, 'kind' => 'assign', 'text' => 'ن', 'read' => false, 'created_at' => now()]);   // يُفرَّع إلى الهواتف بعد حفظه

        return count($this->sent->sent) - $before;
    }

    private function confirmed(User $u): static
    {
        $this->actingAs($u)->post('/stepup', ['answer' => 'Secret!2026x', 'next' => '/admin/security']);

        return $this->actingAs($u);
    }

    public function test_إنهاء_كلِّ_جلسات_شخصٍ_يُخرج_هاتفَه(): void
    {
        $phone = $this->phone($this->employee);
        $web = $this->web($this->employee);
        $this->assertSame(1, $this->pushes($this->employee));

        $this->confirmed($this->owner)->post(route('security.user.revoke', $this->employee->id))
            ->assertRedirect()->assertSessionHas('ok', fn ($m) => str_contains((string) $m, '2'));

        $this->assertTrue((bool) $web->fresh()->revoked);
        $this->assertOut($phone, $this->employee, 'إنهاءُ المالك لكلِّ الجلسات');
        $this->assertSame((string) $this->owner->id, (string) SessionLog::find($web->id)->revoked_by);
    }

    public function test_وعدا_جلستي_وبقيّةُ_أجهزتي_يُخرجان_الهاتف_ويبقيان_الجلسةَ_الحالية(): void
    {
        // «عدا جلسة المنفّذ» من مركز الأمان
        $phone = $this->phone($this->employee);
        $this->confirmed($this->owner)->post(route('security.user.revokeothers', $this->employee->id))->assertRedirect();
        $this->assertOut($phone, $this->employee, 'إنهاءُ ما عدا جلستي');

        // «إنهاء الجلسات الأخرى» من صفحته هو
        $phone = $this->phone($this->employee);
        [$mine, $other] = [$this->web($this->employee), $this->web($this->employee)];
        $this->actingAs($this->employee)->withSession(['hub.sl' => $mine->id])->post(route('mysec.session.others'))->assertRedirect();
        $this->assertSame([false, true], [(bool) $mine->fresh()->revoked, (bool) $other->fresh()->revoked]);
        $this->assertOut($phone, $this->employee, 'إنهاءُ بقيّة أجهزتي');
    }

    public function test_هاتفٌ_أُنهيت_جلستُه_وحدَه_تسكت_إشعاراتُه_وحدَها(): void
    {
        [$lost, $kept] = [$this->phone($this->employee), $this->phone($this->employee)];
        $this->deleteJson('/api/mobile/v1/auth/sessions/' . $lost['session'], [], $this->bearer($kept['access']))->assertOk();
        $this->assertNotNull($lost['push']->fresh()->revoked_at, 'الهاتفُ الذي أُخرج ما زالت إشعاراتُه تصله');
        $this->assertNull($kept['push']->fresh()->revoked_at);
        $this->assertSame(1, $this->pushes($this->employee));

        // ومن مركز منصّة الجوال
        Auth::forgetGuards();
        $this->confirmed($this->owner)->post(route('mobileplatform.session.revoke', $kept['session']))->assertRedirect();
        $this->assertSame(0, $this->pushes($this->employee));
    }

    /** دخل الهاتفُ نفسُه من جديد، ثم أُنهيت جلستُه القديمة: إشعاراتُ الجديدة باقية */
    public function test_إنهاءُ_جلسةٍ_قديمة_لا_يُسكت_هاتفاً_دخل_بعدها(): void
    {
        $uuid = (string) Str::uuid();
        $old = $this->phone($this->employee, $uuid);
        $this->travel(5)->minutes();
        $new = $this->phone($this->employee, $uuid);
        $this->assertSame($old['install'], $new['install']);

        $this->deleteJson('/api/mobile/v1/auth/sessions/' . $old['session'], [], $this->bearer($new['access']))->assertOk();
        $this->assertSame(1, $this->pushes($this->employee), 'سكت الهاتفُ الداخلُ الآن');

        // وخروجُه هو يُسكته ولو بقيت له جلسةٌ أقدم
        MobileSession::whereKey($old['session'])->update(['revoked_at' => null]);
        $this->postJson('/api/mobile/v1/auth/logout', [], $this->bearer($new['access']))->assertOk();
        $this->assertSame(0, $this->pushes($this->employee));
    }

    /** D-007: إيقافُ الحساب يقطع الأبوابَ الأربعة في الطلب التالي، ولا تعود جلساتُه بإعادة تفعيله */
    public function test_إيقافُ_الحساب_يقطع_أبوابَه_الأربعة(): void
    {
        $phone = $this->phone($this->employee);
        $web = $this->web($this->employee);
        $plain = 'lyn_' . Str::random(40);
        ApiToken::create(['user_id' => $this->employee->id, 'name' => 'تكامل', 'token_hash' => hash('sha256', $plain), 'created_at' => now()]);
        $this->withHeaders(['Authorization' => 'Bearer ' . $plain])->getJson('/api/v1/me')->assertOk();
        $this->assertSame(1, $this->pushes($this->employee));

        $this->confirmed($this->owner)->put(route('users.update', $this->employee->id), ['name' => $this->employee->name, 'email' => $this->employee->email,
            'role_id' => $this->employee->role_id, 'status' => 'موقوف'])->assertSessionHasNoErrors();
        $this->assertFalse($this->employee->fresh()->isActive());

        // ١ الويب
        $this->actingAs($this->employee->fresh())->withSession(['hub.sl' => $web->id])->get(route('profile.edit'))->assertRedirect(route('login'));
        // ٢ التطبيق: قراءةً وتجديداً، والردُّ يسمّي السبب
        Auth::forgetGuards();
        $this->getJson('/api/mobile/v1/context', $this->bearer($phone['access']))->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->assertContains($this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $phone['refresh']])->status(), [401, 403]);
        // ٣ مفتاحُ التكامل
        $this->withHeaders(['Authorization' => 'Bearer ' . $plain])->getJson('/api/v1/me')->assertStatus(403);
        // ٤ إشعاراتُ الجوال
        $this->assertSame(0, $this->pushes($this->employee), 'حسابٌ موقوفٌ وصلته إشعارات');

        // وإعادةُ تفعيله تفتح بابَ الدخول ولا تبعث ما كان مفتوحاً قبل الإيقاف
        $this->employee->fresh()->update(['status' => 'نشط']);
        Auth::forgetGuards();
        $this->assertTrue((bool) $web->fresh()->revoked, 'جلسةُ الويب القديمة عادت حيّة');
        $this->assertOut($phone, $this->employee, 'إعادةُ التفعيل');
        $this->withHeaders(['Authorization' => 'Bearer ' . $plain])->getJson('/api/v1/me')->assertOk();
    }

    /** ومن حُذف، أو انتهت مدّةُ حسابه بلا حفظٍ ولا حدث، لا يصل هاتفَه شيء */
    public function test_المحذوفُ_ومن_انتهت_مدّتُه_لا_تصلهما_إشعارات(): void
    {
        $phone = $this->phone($this->employee);
        User::whereKey($this->employee->id)->update(['expires_at' => now()->addDay()->toDateString()]);
        $this->assertSame(1, $this->pushes($this->employee));
        $this->travel(2)->days();
        $this->assertSame(0, $this->pushes($this->employee), 'حسابٌ انتهت مدّتُه وصلته إشعارات');
        $this->travelBack();

        $this->actingAs($this->owner)->delete(route('users.destroy', $this->employee->id))->assertSessionHasNoErrors();
        $this->assertNotNull(MobileSession::find($phone['session'])->revoked_at);
        $this->assertSame(0, $this->pushes($this->employee), 'حسابٌ محذوفٌ وصلته إشعارات');
    }

    /** «أين حسابك مفتوح»: يرى صاحبُه هاتفَه بين جلساته ويُنهيه بزرّه، ولا يرى هاتفَ غيره ولا يُنهيه */
    public function test_صفحةُ_جلساتي_تعرض_التطبيقَ_وتُنهيه(): void
    {
        [$mine, $his] = [$this->phone($this->employee), $this->phone($this->owner)];
        MobileInstallation::whereKey($mine['install'])->update(['device_model' => 'Pixel 8']);
        MobileInstallation::whereKey($his['install'])->update(['device_model' => 'Galaxy S24']);
        $old = MobileSession::find($mine['session'])->replicate()->fill(['refresh_hash' => 'h-old', 'access_hash' => 'a-old', 'refresh_expires_at' => now()->subDay()]);
        $old->save();
        Auth::forgetGuards();

        $page = $this->actingAs($this->employee)->get(route('mysec.index'))->assertOk()->assertSee('التطبيق على Pixel 8')->assertDontSee('Galaxy S24');
        $this->assertSame(1, substr_count($page->getContent(), '<b>التطبيق على'), 'جلسةٌ انتهت ما زالت معروضةً مفتوحة');
        $this->actingAs($this->employee)->post(route('mysec.session.revoke', $his['session']))->assertNotFound();
        $this->assertNull(MobileSession::find($his['session'])->revoked_at);

        $this->actingAs($this->employee)->post(route('mysec.session.revoke', $mine['session']))->assertRedirect()->assertSessionHas('ok');
        $this->assertOut($mine, $this->employee, 'إنهاءُ هاتفي من صفحتي');
        $this->actingAs($this->employee)->get(route('mysec.index'))->assertOk()->assertDontSee('Pixel 8');
    }

    /** وما اختار صاحبُه أن يصله على تلجرامه، وما أُجّل إلى نهاية الهدوء، لا يخرجان إلى حسابٍ أُوقف أو انتهت مدّتُه */
    public function test_لا_تلجرامَ_ولا_مؤجَّلَ_لحسابٍ_مغلق(): void
    {
        $this->hubSetting('notify.tg_token', 'T:1');
        $this->employee->update(['prefs' => ['channels' => ['work' => ['push', 'tg']]], 'notify_prefs' => ['tg' => '77']]);
        $this->phone($this->employee);
        $say = fn () => HubNotification::create(['user_id' => $this->employee->id, 'kind' => 'assign', 'text' => 'ن', 'read' => false, 'created_at' => now()]);
        $tg = fn () => OutboxMessage::where('channel', 'tg')->where('user_id', $this->employee->id)->count();
        $say();
        $this->assertSame(1, $tg());

        $held = OutboxMessage::create(['user_id' => $this->employee->id, 'kind' => 'assign', 'channel' => 'push', 'notification_id' => $say()->id, 'text' => 'ن', 'state' => 'queued', 'held_until' => now()->subMinute(), 'created_at' => now()]);
        $this->assertNull(HeldMessage::moot($held));
        $before = $tg();

        $this->employee->update(['expires_at' => now()->subDay()->toDateString()]);
        $say();
        $this->assertSame($before, $tg(), 'حسابٌ انتهت مدّتُه وصله تلجرام');
        $this->assertSame('حسابُ صاحبها غيرُ نشط', HeldMessage::moot($held->fresh()));
    }

    /** وتغييرُ كلمة المرور يُخرج الهاتفَ بإشعاراته */
    public function test_كلمةٌ_جديدة_تُسكت_الهاتفَ_الخارج(): void
    {
        $phone = $this->phone($this->employee);
        MobileSessionService::revokeAllForUser($this->employee, 'تغييرُ كلمة المرور');
        $this->assertOut($phone, $this->employee, 'تغييرُ الكلمة');
        $this->assertSame(1, MobileInstallation::count());
    }
}
