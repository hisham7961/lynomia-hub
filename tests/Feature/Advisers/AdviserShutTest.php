<?php

namespace Tests\Feature\Advisers;

use App\Models\ApiToken;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\Advisers\AdviserScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** ما لا يبلغه المستشار: كلُّ بابٍ في النظام غير صفحاته، ولو كُتب له دورُ المالك */
class AdviserShutTest extends AdviserCase
{
    private const HIS = ['adviser.', 'logout', 'profile.edit', 'profile.update', 'profile.password', 'profile.2fa.'];

    /** أبوابٌ للناس كلِّهم بلا حساب: لا تسأل من أنت */
    private const PUBLIC = ['login', 'healthz', 'csp.', 'pwa.', 'sign.', 'share.', 'password.', 'activate.', 'recover.', 'hooks.', 'sso.', 'mobile.auth.', 'mobile.health', 'mobile.openapi', 'mobile.app_config', 'endpoint.', 'enroll.', 'storage.', 'connect.hook'];

    public function test_كل_مسار_مسجل_مغلق_عليه(): void
    {
        [, $u] = $this->standing();
        $u = $this->swollen($u);
        $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addHour()->timestamp]);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $open = $seen = [];
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            $web = in_array('web', $route->gatherMiddleware(), true);
            if (! $web || ! in_array('auth', $route->gatherMiddleware(), true) || Str::startsWith($name, self::HIS)) continue;
            $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => ['module' => 'contracts', 'id' => $this->case->id][$m[1]] ?? $this->paper->id, $route->uri());
            $method = $route->methods()[0];
            $r = $this->call($method, '/' . $uri);
            $seen[] = $name;
            $ok = $r->getStatusCode() === 404 || ($r->getStatusCode() === 302 && $r->headers->get('Location') === route('adviser.home'));
            if (! $ok) $open[] = $method . ' ' . $uri . ' (' . $name . ') ' . $r->getStatusCode() . ' ' . $r->headers->get('Location');
            $this->app['auth']->setUser($u);
        }
        $this->assertSame([], $open);
        $this->assertGreaterThan(300, count($seen));
    }

    public function test_لا_يدخل_من_الجوال_ولا_بمفتاح_واجهة_ولا_برمز_قديم(): void
    {
        [, $u] = $this->standing();
        $u->forceFill(['totp_enabled' => false])->save();
        $r = $this->mobileLoginRequest($u->email);
        $r->assertForbidden();
        $this->assertStringNotContainsString('access_token', $r->getContent());

        $u = $this->swollen($u);
        DB::table('api_tokens')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'name' => 'قديم', 'token_hash' => hash('sha256', 'lyn_old'), 'created_at' => now()]);
        foreach (['me', 'modules', 'contracts', 'search?q=عقد'] as $path) $this->withHeaders(['Authorization' => 'Bearer lyn_old'])->getJson('/api/v1/' . $path)->assertForbidden();
    }

    public function test_كل_مسار_جوال_مغلق_على_جلسة_بقيت_له(): void
    {
        $was = $this->manager();
        $token = $this->mobileLogin($was)['access_token'];
        $this->withHeaders($this->bearer($token))->getJson('/api/mobile/v1/bootstrap')->assertOk();
        DB::table('users')->where('id', $was->id)->update(['account_type' => User::ADVISER]);
        $this->app['auth']->forgetGuards();
        $open = [];
        $n = 0;
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! str_starts_with($route->uri(), 'api/mobile/v1') || Str::startsWith($name, self::PUBLIC)) continue;
            $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $m[1] === 'module' ? 'contracts' : $this->case->id, $route->uri());
            $this->app['auth']->forgetGuards();
            $r = $this->withHeaders($this->bearer($token))->json($route->methods()[0], '/' . $uri);
            $n++;
            if (! in_array($r->getStatusCode(), [401, 403, 404, 429], true)) $open[] = $name . ' ' . $r->getStatusCode();
        }
        $this->assertSame([], $open);
        $this->assertGreaterThan(60, $n);
    }

    public function test_لا_إشعار_له_ولا_يُختار_في_شيء(): void
    {
        [$e, $u] = $this->standing();
        hub_notify($u->id, 'assign', 'أُسندت إليك مهمة', 'cases', $this->case->id);
        HubNotification::create(['user_id' => $u->id, 'kind' => 'alert', 'text' => 'تنبيه']);
        $this->assertSame(0, HubNotification::query()->where('user_id', $u->id)->count());

        $this->actingAs($this->owner);
        foreach (hub_modules() as $key => $def) foreach ($def['fields'] ?? [] as $f) {
            if (($f['type'] ?? '') !== 'ref' || ($f['ref'] ?? '') !== 'users') continue;
            $this->assertArrayNotHasKey($u->id, collect(hub_ref_options('users'))->all(), $key . '.' . $f['key']);
            break 2;
        }
        $this->get(route('m.create', 'tasks'))->assertOk()->assertDontSee($u->name);
        $this->get('/dm')->assertOk()->assertDontSee($u->name);
        $this->assertSame([], hub_company_ids($u));
        $this->assertFalse(hub_can($this->swollen($u), 'contracts', 'v') && hub_read('contracts', $u)->exists());
        $this->assertSame(0, \App\Models\Contract::query()->tap(fn ($q) => hub_scope($q, 'contracts', $u))->count());
        unset($e);
    }

    public function test_لا_يُسند_إليه_عمل_ولو_كُتب_معرّفه(): void
    {
        [, $u] = $this->standing();
        $this->confirmed($this->owner);
        $n = 0;
        $took = [];
        foreach (hub_modules() as $key => $def) foreach ($def['fields'] ?? [] as $f) {
            if ($key === 'users' || ($f['type'] ?? '') !== 'ref' || ($f['ref'] ?? '') !== 'users') continue;
            $this->post(route('m.store', $key), [$f['key'] => empty($f['multi']) ? $u->id : [$u->id]]);
            if (! session('errors')?->has($f['key'])) $took[] = $key . '.' . $f['key'];
            session()->forget('errors');
            $n++;
        }
        $this->assertSame(['assets.holderId', 'stations.currentEmployeeId', 'endpoints.employeeId'], $took);   // لا تُكتب من النموذج: محضرُ التسليم، وإسنادُ المحطة وهو لا يقبل حساباً من الخارج، وحاملُ الأصل
        $this->assertGreaterThan(10, $n);
        $this->assertTrue(validator(['userId' => $u->id, 'at' => '2027-03-10'], \App\Support\Assets\CustodyHandover::handoverRules())->fails());
    }

    public function test_حسابه_يبقى_بلا_دور_ولا_يتبدل_نوعه(): void
    {
        [, $u] = $this->standing();
        $u->forceFill(['role_id' => $this->owner->role_id, 'companies' => [$this->co->id]])->save();
        $this->assertSame([null, []], [$u->fresh()->role_id, $u->fresh()->companies]);
        $this->actingAs($this->owner)->get(route('users.edit', $u->id))->assertStatus(422);
        foreach ([[$u, 'client'], [$this->asker, User::ADVISER]] as [$who, $to]) {
            try {
                $who->forceFill(['account_type' => $to])->save();
                $this->fail('تبدّل النوع');
            } catch (\LogicException) {
                $who->refresh();
            }
        }
    }

    public function test_لا_يفتح_شيئاً_قبل_التحقق_بخطوتين_ولا_بعد_إيقاف_حسابه(): void
    {
        [$e, $u] = $this->standing();
        $u->forceFill(['totp_enabled' => false])->save();
        $this->actingAs($u->fresh())->get(route('adviser.home'))->assertRedirect(route('profile.edit'));
        $this->get(route('adviser.paper', [$e->id, $this->share($e)->id]))->assertRedirect(route('profile.edit'));
        $this->get(route('profile.edit'))->assertOk()->assertSee('فعّل التحقق بخطوتين أولاً')->assertDontSee(route('portal.home'));
        $u->forceFill(['totp_enabled' => true, 'status' => 'موقوف'])->save();
        $this->assertNotSame(200, $this->actingAs($u->fresh())->get(route('adviser.home'))->getStatusCode());
    }

    public function test_صفحاته_له_وحده(): void
    {
        [$e, $u] = $this->standing();
        $this->actingAs($this->owner)->get(route('adviser.home'))->assertForbidden();
        $this->actingAs($this->asker)->get(route('adviser.show', $e->id))->assertForbidden();
        $this->actingAs($u)->get(route('law.advisers.index'))->assertNotFound();
        $this->assertSame([], AdviserScope::companyIds($this->swollen($u)));
        $this->app['auth']->forgetGuards();
        $this->get(route('adviser.home'))->assertRedirect(route('login'));
    }

    public function test_قارئ_الأوراق_لا_يفتح_له_إلا_ما_سُلّم(): void
    {
        [$e, $u] = $this->standing();
        foreach ([$u, $this->swollen($u)] as $who) {
            DocumentPolicy::forget();
            $this->assertTrue(DocumentPolicy::allows($who, $this->paper, 'preview'));
            $this->assertFalse(DocumentPolicy::allows($who, $this->paper, 'download'));
            $this->assertFalse(DocumentPolicy::allows($who, $this->other, 'preview'));
            $this->assertSame([], DocumentPolicy::filterListable($who, collect([$this->other]))->all());
        }
        CompanyFeatures::set($this->owner, AdviserScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        DocumentPolicy::forget();
        $this->assertFalse(DocumentPolicy::allows($u->fresh(), $this->paper, 'preview'));
        unset($e);
    }
}
