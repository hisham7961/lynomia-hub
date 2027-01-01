<?php

namespace Tests\Feature\Review38;

use App\Models\MobileSession;
use App\Models\Role;
use App\Models\User;
use App\Support\Mobile\MobilePlatform;
use App\Support\Mobile\MobileSessionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

class MobileLostPairTest extends TestCase
{
    use InteractsWithMobileAuth;

    private function in(?User $u = null): array
    {
        if ($u === null) {
            $this->seedCore();
            $this->travelTo(now()->startOfDay()->addHours(10));
        }

        return $this->mobileLoginRequest(($u ?? $this->employee)->email)->assertOk()->json('data');
    }

    private function turn(string $t, string $ip = '127.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $t]);
    }

    private function me(string $a, string $ip = '127.0.0.1')
    {
        app('auth')->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/api/mobile/v1/home', ['Authorization' => 'Bearer ' . $a]);
    }

    private function alerts(): int
    {
        return DB::table('notifications_hub')->where('kind', 'sec')->where('user_id', $this->employee->id)->count();
    }

    /** أ: التطبيقُ على SESSION_REVOKED يُنهي جلستَه ولا يدوّر (api_client.dart)، فلا يكشف السارقَ أحد */
    public function test_a_the_phone_showing_its_killed_pair_exposes_the_thief(): void
    {
        $a = $this->in();
        $mine = $this->turn($a['refresh_token'])->assertOk()->json('data');       // وصل الهاتفَ ولم يستعمله بعد
        $thief = $this->turn($a['refresh_token'])->json('data');
        $this->me($mine['access_token'])->assertStatus(401)->assertJsonPath('code', 'SESSION_REVOKED');
        // الهاتفُ خرج. والسارقُ يبقى أيّاماً
        for ($d = 0; $d < 3 && isset($thief['refresh_token']); $d++) {
            $this->travel(20)->days();
            $thief = $this->turn($thief['refresh_token'])->json('data');
        }
        $this->assertSame([0, 1], [MobileSession::whereNull('revoked_at')->count(), $this->alerts()], 'السارقُ حيٌّ بعد ٦٠ يوماً ولم يُنذَر أحد');
    }

    /** أ/د: تدويرُ الزوج نفسِه برمزه دليلُ وصوله */
    public function test_a_a_pair_whose_refresh_token_was_presented_was_heard(): void
    {
        $a = $this->in();
        $b = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->turn($b['refresh_token'])->assertOk();
        $this->turn($a['refresh_token'])->assertStatus(401);
    }

    /** د: طلبٌ رُدّ 403/503 حمل الزوجَ، فقد وصل */
    public function test_d_a_refused_request_still_marks_the_pair_heard(): void
    {
        $a = $this->in();
        $this->employee->forceFill(['allowed_ips' => '127.0.0.1'])->save();
        $b = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->me($b['access_token'], '9.9.9.9')->assertStatus(403);
        $this->turn($a['refresh_token'])->assertStatus(401);
    }

    public static function ends(): array
    {
        return array_combine($k = ['logout', 'logoutAll', 'destroy', 'admin', 'password', 'suspend', 'delete', 'expired', 'replay', 'handover'], array_map(fn ($x) => [$x], $k));
    }

    #[DataProvider('ends')]
    public function test_b_nothing_ended_comes_back(string $how): void
    {
        $a = $this->in();
        $b = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $h = ['Authorization' => 'Bearer ' . $b['access_token']];
        $s = MobileSession::whereNull('revoked_at')->firstOrFail();
        match ($how) {
            'logout' => $this->postJson('/api/mobile/v1/auth/logout', [], $h)->assertOk(),
            'logoutAll' => $this->postJson('/api/mobile/v1/auth/logout-all', [], $h)->assertOk(),
            'destroy', 'admin' => MobileSessionService::revokeSession($s, 'x'),
            'password' => [$this->travel(2)->seconds(), $this->employee->forceFill(['password_changed_at' => now()])->save()],
            'suspend' => [$this->employee->fresh()->update(['status' => 'موقوف']), $this->employee->fresh()->update(['status' => 'نشط'])],
            'delete' => $this->employee->fresh()->delete(),
            'expired' => $s->forceFill(['refresh_expires_at' => now()->subSecond()])->save(),
            'replay' => [$this->me($b['access_token'])->assertOk(), $this->turn($a['refresh_token'])->assertStatus(401)],
            'handover' => $this->postJson('/api/mobile/v1/auth/login', $this->loginPayload($this->viewer->email, 'Secret!2026x', DB::table('mobile_installations')->value('installation_uuid')))->assertOk(),
        };
        $this->travel(5)->seconds();
        app('auth')->forgetGuards();
        foreach ([$a, $b, $a] as $t) $this->turn($t['refresh_token'])->assertStatus(401);
        $this->me($a['access_token'])->assertStatus(401);
        $this->me($b['access_token']);
        $this->assertSame(0, MobileSession::where('user_id', $this->employee->id)->whereNull('revoked_at')->where('refresh_expires_at', '>', now())->count());
    }

    /** هـ: ردٌّ حُفظ قبل حجب الحقل يُعاد به بعد أن دُوّر الرمزُ ومضى يوم */
    public function test_e_a_kept_reply_does_not_show_a_field_hidden_since(): void
    {
        $a = $this->in();
        $u = $this->employee;
        $post = fn ($t) => $this->postJson('/api/mobile/v1/clients', ['name' => 'عميل', 'phone' => '0555918273'], ['Authorization' => 'Bearer ' . $t, 'Idempotency-Key' => 'k1']);
        $post($a['access_token'])->assertCreated();
        $this->travel(1)->seconds();
        Role::whereKey($u->role_id)->firstOrFail()->update(['field_rules' => ['clients' => ['phone' => 'hide']]]);
        $this->travel(1)->days();
        $b = $this->turn($a['refresh_token'])->assertOk()->json('data');
        app('auth')->forgetGuards();
        $again = $post($b['access_token'])->assertCreated();
        $this->assertMaskedValueAbsent($again->getContent(), '0555918273');
        $this->assertNotEmpty($again->json('data.id'));
    }

    public function test_e_keys_stay_with_their_person_and_body(): void
    {
        $a = $this->in();
        $post = function ($t, $name) {
            app('auth')->forgetGuards();

            return $this->postJson('/api/mobile/v1/clients', ['name' => $name], ['Authorization' => 'Bearer ' . $t, 'Idempotency-Key' => 'k1']);
        };
        $first = $post($a['access_token'], 'أول')->assertCreated();
        $b = $this->turn($a['refresh_token'])->json('data');
        $post($b['access_token'], 'ثانٍ')->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame($first->getContent(), $post($b['access_token'], 'أول')->getContent());
        $o = $this->postJson('/api/mobile/v1/auth/login', $this->loginPayload($this->owner->email, 'Secret!2026x', DB::table('mobile_installations')->value('installation_uuid')))->assertOk()->json('data');
        $post($o['access_token'], 'أول')->assertCreated()->assertHeaderMissing('X-Idempotent-Replay');
    }

    /** و: جهازٌ دُوّر رمزُه كثيراً: جلستُه الحيّةُ التي لم تُستعمل تقع آخرَ القائمة فتُقصّ */
    public function test_f_the_live_unused_session_is_on_the_device_page(): void
    {
        $a = $this->in();
        for ($i = 0; $i < 21; $i++) {
            $this->travel(16)->minutes();
            $a = $this->turn($a['refresh_token'], '10.0.0.' . ($i + 1))->assertOk()->json('data');
            if ($i < 20) $this->me($a['access_token'])->assertOk();
        }
        $live = MobileSession::whereNull('revoked_at')->firstOrFail();
        $d = MobilePlatform::deviceDetail((string) $live->installation_id);
        $this->assertContains($live->id, collect($d['sessions'])->pluck('id')->all());
    }

    public function test_f_lists_open_with_an_unused_pair(): void
    {
        $this->seedCore();
        $a = $this->in($this->owner);
        $this->turn($a['refresh_token'])->assertOk();
        $this->actingAs($this->owner)->get(route('mysec.index', [], false))->assertOk();
        $this->assertCount(2, MobilePlatform::sessions()->items());
        $live = MobileSession::whereNull('revoked_at')->firstOrFail();
        foreach (['sessions', 'devices'] as $tab) $this->get('/admin/mobile-platform?tab=' . $tab . '&session=' . $live->id)->assertOk();
    }

    public function test_post_chunk_meets_the_same_doors(): void
    {
        $r = collect(app('router')->getRoutes())->first(fn ($x) => $x->getName() === 'mobile.files.upload_chunk');
        $this->assertEqualsCanonicalizing(['PUT', 'POST'], $r->methods());
        $a = $this->in();
        $h = ['Authorization' => 'Bearer ' . $a['access_token'], 'Accept' => 'application/json'];
        $f = fn () => UploadedFile::fake()->createWithContent('a.txt', 'x');
        foreach (['post', 'put'] as $verb) {
            $this->{$verb}('/api/mobile/v1/files/upload-session/bad!/chunk', ['i' => 0, 'chunk' => $f()], $h)->assertStatus(422);
            $id = \App\Support\Collaboration\ChunkedUpload::token();
            $this->{$verb}("/api/mobile/v1/files/upload-session/$id/chunk", ['i' => 3, 'chunk' => $f()], $h)->assertStatus(422);
        }
    }
}
