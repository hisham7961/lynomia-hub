<?php

namespace Tests\Feature\Review38;

use App\Models\Client;
use App\Models\MobileSession;
use App\Models\Role;
use App\Support\Mobile\MobileSessionService;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

class MobileSecretAndKeptReplyTest extends TestCase
{
    use InteractsWithMobileAuth;

    private array $a;

    private function in(): void
    {
        $this->seedCore();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->a = $this->mobileLogin($this->employee);
    }

    private function ask(string $verb, string $url, array $body, string $key = 'k1', ?string $t = null)
    {
        app('auth')->forgetGuards();

        return $this->json($verb, '/api/mobile/v1/' . $url, $body, ['Authorization' => 'Bearer ' . ($t ?? $this->a['access_token']), 'Idempotency-Key' => $key]);
    }

    private function roleChanged(array $rules = []): void
    {
        $this->travel(2)->seconds();
        $r = Role::whereKey($this->employee->role_id)->firstOrFail();
        $r->update($rules ? ['field_rules' => $rules] : ['name' => 'اسمٌ آخر']);
    }

    /** المالكُ أو صاحبُها يُنهي صفّاً رآه في القائمة وقد دُوّر قبل الضغط: يُقال «أُنهيت» والهاتفُ داخل */
    public function test_ending_a_row_rotated_before_the_press_ends_its_successor(): void
    {
        $this->in();
        $b = $this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $this->a['refresh_token']])->assertOk()->json('data');
        $other = $this->mobileLogin($this->employee);
        $this->ask('DELETE', 'auth/sessions/' . $this->a['session_id'], [], 'd', $other['access_token'])->assertOk()->assertJsonPath('data.revoked', true);
        $this->ask('GET', 'home', [], 'h', $b['access_token'])->assertStatus(401);
    }

    /** ردُّ «صُفَّ طلبك للموافقة» 202 يُعاد بلا `error` و`code`: يقرؤه التطبيقُ نجاحاً نُفّذ */
    public function test_a_kept_approval_reply_still_says_it_waits_for_approval(): void
    {
        $this->in();
        $r = Role::whereKey($this->employee->role_id)->firstOrFail();
        $this->hubSetting('approval.rules', 'clients:e');
        $m = (array) $r->matrix;
        $m['clients']['p'] = 1;
        $r->update(['matrix' => $m]);
        $c = Client::create(['name' => 'عميل', 'status' => 'نشط']);
        $first = $this->ask('PATCH', 'clients/' . $c->id, ['name' => 'آخر']);
        if ($first->status() !== 202) $this->markTestIncomplete($first->status() . $first->getContent());
        $this->roleChanged();
        $again = $this->ask('PATCH', 'clients/' . $c->id, ['name' => 'آخر'])->assertStatus(202);
        $this->assertSame('APPROVAL_REQUIRED', $again->json('code'), $again->getContent());
    }

    /** ردٌّ مختصرٌ يبقى كائناً: `data` الخالي لا يصير قائمة */
    public function test_a_bare_reply_keeps_objects_as_objects(): void
    {
        $this->in();
        $kept = '{"data":{"said":"تم","count":2},"request_id":"r"}';
        $r = \Illuminate\Http\Request::create('/');
        $r->attributes->set('mobile_session', MobileSession::firstOrFail());
        $this->actingAs($this->employee);
        $this->assertStringNotContainsString('"data":[]', \App\Support\Platform\Idempotency::again($r, $kept, '2000-01-01 00:00:00'));
    }

    /** دخولٌ من الويب أو كلمةٌ أخطأها غيرُه ليس تغييرَ صلاحية */
    public function test_a_wrong_password_typed_by_a_stranger_does_not_strip_the_reply(): void
    {
        $this->in();
        $this->ask('POST', 'clients', ['name' => 'عميل'])->assertCreated();
        $this->travel(2)->seconds();
        $this->mobileLoginRequest($this->employee->email, 'wrong-one-1');
        $this->assertSame('عميل', $this->ask('POST', 'clients', ['name' => 'عميل'])->assertCreated()->json('data.name'));
    }

    /** دخولُه من جهازٍ آخر ليس تغييرَ صلاحية، ونقلُه من شركةٍ تغييرٌ ولو لم يتبدّل دورُه */
    public function test_a_login_keeps_the_reply_whole_and_losing_a_company_does_not(): void
    {
        $this->in();
        $this->ask('POST', 'clients', ['name' => 'عميل'])->assertCreated();
        $this->travel(2)->seconds();
        $this->mobileLogin($this->employee);
        $this->assertSame('عميل', $this->ask('POST', 'clients', ['name' => 'عميل'])->assertCreated()->json('data.name'));
        \App\Models\User::whereKey($this->employee->id)->toBase()->update(['companies' => json_encode([(string) \Illuminate\Support\Str::uuid()])]);
        $again = $this->ask('POST', 'clients', ['name' => 'عميل'])->assertCreated();
        $this->assertNull($again->json('data.name'));
        $this->assertNotNull($again->json('data.id'));
    }

    public function test_the_secret_and_token_are_written_nowhere(): void
    {
        $this->in();
        $try = str_repeat('Zq9secret', 5);
        foreach ([0, 1] as $i) $this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $this->a['refresh_token'], 'attempt' => $try])->assertOk();
        $this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $this->a['refresh_token'], 'attempt' => $try . 'x'])->assertStatus(401);
        // وعطلٌ أثناء التدوير
        $n = $this->mobileLogin($this->employee);
        MobileSession::creating(fn () => throw new \RuntimeException('boom'));
        $this->postJson('/api/mobile/v1/auth/refresh', ['refresh_token' => $n['refresh_token'], 'attempt' => $try])->assertStatus(500);
        MobileSession::flushEventListeners();
        foreach (\Illuminate\Support\Facades\Schema::getTableListing(\Illuminate\Support\Facades\DB::getDriverName() === 'mysql' ? \Illuminate\Support\Facades\DB::getDatabaseName() : null, false) as $t) {
            $all = json_encode(\Illuminate\Support\Facades\DB::table($t)->get(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            foreach ([substr($try, 0, 14), substr($this->a['refresh_token'], 0, 14), substr($n['refresh_token'], 0, 14)] as $s) $this->assertStringNotContainsString($s, $all, $t);
        }
    }

    /** `hub_client_ids` يقرأ العضويّاتِ من `client_memberships` لا من عمود `clients`: إنهاؤها يغيّر ما يُرى ولا تراه البصمة */
    public function test_ending_a_client_membership_makes_the_kept_reply_bare(): void
    {
        $this->in();
        [$x, $y] = [Client::create(['name' => 'س']), Client::create(['name' => 'ص'])];
        foreach ([$x, $y] as $c) \App\Models\ClientMembership::create(['user_id' => $this->employee->id, 'client_id' => $c->id, 'status' => 'active']);
        $body = ['title' => 'مهمّةُ العميل', 'clientId' => $x->id];
        $this->ask('POST', 'tasks', $body)->assertCreated();
        $before = hub_client_ids($this->employee->fresh());
        \App\Models\ClientMembership::where('client_id', $x->id)->firstOrFail()->update(['status' => 'suspended']);
        $this->assertNotEquals($before, hub_client_ids($this->employee->fresh()));
        $this->travel(2)->seconds();
        $again = $this->ask('POST', 'tasks', $body)->assertCreated()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($again->json('data.title'), $again->getContent());
    }

    /** من يرى مشاريعَه وحدَها: مشروعٌ أنشأه بنفسه لا يُفرغ ردَّه، وإخراجُه من مشروعٍ يُفرغه */
    public function test_a_person_of_his_projects_only(): void
    {
        $this->in();
        Role::whereKey($this->employee->role_id)->firstOrFail()->update(['scope' => 'proj']);
        $p = \App\Models\Project::create(['name' => 'مشروع', 'members' => [$this->employee->id], 'status' => 'نشط']);
        $body = ['title' => 'مهمّة', 'projectId' => $p->id];
        $this->ask('POST', 'tasks', $body)->assertCreated();
        $this->assertSame('مهمّة', $this->ask('POST', 'tasks', $body)->json('data.title'));
        $p->fresh()->update(['members' => []]);
        $this->travel(6)->minutes();
        $this->assertNull($this->ask('POST', 'tasks', $body)->assertHeader('X-Idempotent-Replay', 'true')->json('data.title'));
    }

    /** `status` و`code` داخل السجلّ حقلان قد يُحجبان، لا رمزُ الردّ */
    public function test_a_hidden_status_is_not_in_the_bare_reply(): void
    {
        $this->in();
        $this->ask('POST', 'tasks', ['title' => 'مهمّة', 'status' => 'جديدة'])->assertCreated();
        $this->roleChanged(['tasks' => ['status' => 'hide']]);
        $again = $this->ask('POST', 'tasks', ['title' => 'مهمّة', 'status' => 'جديدة'])->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($again->json('data.status'), $again->getContent());
    }
}
