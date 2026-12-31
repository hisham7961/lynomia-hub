<?php

namespace Tests\Feature\Mobile;

use App\Models\Client;
use App\Models\MobileSession;
use App\Support\Mobile\MobileSessionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ردٌّ ضاع في الطريق: لا يُكتب مرّتين، ولا يُخرَج صاحبُه، ولا يُنذَر بهجومٍ لم يقع. والرمزُ المسروقُ يبقى مكشوفاً */
class LostRepliesTest extends TestCase
{
    use InteractsWithMobileAuth;

    /** @return array<string, mixed> */
    private function in(): array
    {
        $this->seedCore();
        $this->travelTo(now()->startOfDay()->addHours(10));

        return $this->mobileLoginRequest($this->owner->email)->assertOk()->json('data');
    }

    private function turn(string $refresh): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $refresh]);
    }

    private function me(string $access): \Illuminate\Testing\TestResponse
    {
        app('auth')->forgetGuards();

        return $this->getJson('/api/mobile/v1/home', ['Authorization' => 'Bearer ' . $access]);
    }

    public function test_a_write_whose_reply_was_lost_is_not_written_again_after_the_token_turned(): void
    {
        $a = $this->in();
        $new = fn (string $access) => $this->postJson('/api/mobile/v1/clients', ['name' => 'عميلُ الردّ الضائع'], ['Authorization' => 'Bearer ' . $access, 'Idempotency-Key' => 'k-lost-1']);
        $new($a['access_token'])->assertCreated();
        $b = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $new($b['access_token'])->assertCreated();
        $this->assertSame(1, Client::where('name', 'عميلُ الردّ الضائع')->count());
        // ودخولٌ آخرُ للشخص نفسِه مالكٌ آخر
        $c = $this->mobileLoginRequest($this->owner->email)->json('data');
        $new($c['access_token'])->assertCreated();
        $this->assertSame(2, Client::where('name', 'عميلُ الردّ الضائع')->count());
    }

    public function test_a_refresh_whose_reply_was_lost_is_answered_again_with_a_new_pair_and_the_lost_one_dies(): void
    {
        $a = $this->in();
        $lost = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->travel(20)->seconds();
        $lost2 = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->travel(20)->seconds();
        $got = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->assertSame(1, MobileSession::whereNull('revoked_at')->count());
        $this->me($lost['access_token'])->assertStatus(401);
        $this->me($lost2['access_token'])->assertStatus(401);
        $this->me($got['access_token'])->assertOk();
        $this->assertSame(0, DB::table('notifications_hub')->where('kind', 'sec')->where('user_id', $this->owner->id)->count());
        $this->turn($got['refresh_token'])->assertOk();
    }

    public function test_it_is_a_replay_once_the_new_pair_was_used_or_a_minute_has_passed(): void
    {
        $a = $this->in();
        $b = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->me($b['access_token'])->assertOk();
        $this->turn($a['refresh_token'])->assertStatus(401)->assertJsonPath('code', 'REFRESH_TOKEN_INVALID');
        $this->me($b['access_token'])->assertStatus(401);

        $c = $this->mobileLoginRequest($this->owner->email)->json('data');
        $d = $this->turn($c['refresh_token'])->assertOk()->json('data');
        $this->travel(61)->seconds();
        $this->turn($c['refresh_token'])->assertStatus(401);
        $this->me($d['access_token'])->assertStatus(401);
        $this->assertSame(0, MobileSession::whereNull('revoked_at')->count());
    }

    public function test_whoever_replays_a_stolen_token_first_is_caught_when_the_other_uses_theirs(): void
    {
        $a = $this->in();
        $mine = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $thief = $this->turn($a['refresh_token'])->assertOk()->json('data');
        $this->me($thief['access_token'])->assertOk();
        // هاتفُ صاحبها يجد رمزَه ميتاً فيدوّر، فتنتهي العائلةُ كلُّها ويُنذَر
        $this->me($mine['access_token'])->assertStatus(401);
        $this->turn($mine['refresh_token'])->assertStatus(401)->assertJsonPath('code', 'REFRESH_TOKEN_INVALID');
        $this->me($thief['access_token'])->assertStatus(401);
        $this->assertSame(1, DB::table('notifications_hub')->where('kind', 'sec')->where('user_id', $this->owner->id)->count());
    }

    public function test_a_session_ended_by_someone_is_not_brought_back_by_the_minute(): void
    {
        $a = $this->in();
        $this->turn($a['refresh_token'])->assertOk();
        MobileSessionService::revokeAllForUser($this->owner, 'خروجٌ من كلِّ الأجهزة');
        $this->turn($a['refresh_token'])->assertStatus(401);
        $this->assertSame(0, MobileSession::whereNull('revoked_at')->count());
    }

    public function test_a_chunk_is_taken_by_post_and_the_contract_says_what_the_end_needs(): void
    {
        $a = $this->in();
        $h = ['Authorization' => 'Bearer ' . $a['access_token'], 'Accept' => 'application/json'];
        $c = Client::create(['name' => 'عميل', 'status' => 'نشط']);
        $id = $this->postJson('/api/mobile/v1/files/upload-session', ['module' => 'clients', 'record_id' => $c->id, 'filename' => 'a.txt'], $h)->assertSuccessful()->json('data.session');
        $this->post("/api/mobile/v1/files/upload-session/{$id}/chunk", ['i' => 0, 'chunk' => UploadedFile::fake()->createWithContent('a.txt', 'سطر')], $h)->assertOk()->assertJsonPath('data.next', 1);
        $paths = \App\Support\Mobile\MobileOpenApi::spec()['paths'];
        $path = current(array_filter(array_keys($paths), fn (string $p) => str_ends_with($p, '/chunk')));
        $this->assertEqualsCanonicalizing(['put', 'post'], array_keys($paths[$path]));
        $end = $paths[str_replace('/chunk', '/complete', $path)]['post']['requestBody']['content']['application/json']['schema'];
        $this->assertEqualsCanonicalizing(['module', 'record_id'], $end['required']);
    }
}
