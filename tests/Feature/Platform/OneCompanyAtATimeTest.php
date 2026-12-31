<?php

namespace Tests\Feature\Platform;

use App\Http\Controllers\Web\RoleController;
use App\Models\Company;
use App\Models\FinDocument;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\AuthorityMark;
use App\Support\Access\OneCompany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** D-016: من سُحبت منه راية الجمع يقرأ شركةً واحدةً في كلِّ طلب، ومن طلب أكثرَ منها رُدّ بسببه ولم يُضيَّق له صمتاً. */
class OneCompanyAtATimeTest extends TestCase
{
    use InteractsWithMobileAuth;

    private Company $a;

    private Company $b;

    private User $one;

    private User $both;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        foreach ([[$this->a, 'INV-A', 111], [$this->b, 'INV-B', 222]] as [$c, $no, $t]) {
            FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'partner' => 'طرف', 'date' => now()->toDateString(), 'total' => $t, 'amount' => $t, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'KWD', 'company_id' => $c->id]);
        }
        $this->one = $this->person('one@test.local', ['combine' => 0]);
        $this->both = $this->person('both@test.local', ['combine' => 1]);
    }

    /** @param array<string, int> $flags @param list<string>|null $companies */
    private function person(string $mail, array $flags, ?array $companies = null, array $matrix = ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]]): User
    {
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => $companies ?? [$this->a->id, $this->b->id]]);
    }

    private function asks(TestResponse $r): void
    {
        $r->assertForbidden()->assertSee(OneCompany::WHY);
    }

    public function test_who_does_not_combine_is_asked_for_one_company_and_reads_it_by_name(): void
    {
        $this->actingAs($this->one);
        foreach (['/', '/m/fin', '/reports/finance', '/morning', '/calendar', '/search?q=INV', '/saved'] as $url) $this->asks($this->get($url));
        $this->get('/m/fin')->assertSee('شركة النخيل')->assertSee('شركة الصفصاف')->assertDontSee('INV-A')->assertDontSee('لا شركة في نطاقك');

        $this->post(route('company.switch'), ['company' => $this->b->id])->assertRedirect();
        $this->get('/m/fin')->assertOk()->assertSee('INV-B')->assertDontSee('INV-A')->assertSee('<option value="' . $this->b->id . '" selected', false)->assertDontSee('كل الشركات');
        $this->get('/reports/finance')->assertOk();

        // والعودةُ إلى الكلِّ تُردّ بسببها، ويبقى ما اختاره
        $this->post(route('company.switch'), ['company' => ''])->assertForbidden();
        $this->get('/m/fin')->assertOk()->assertSee('INV-B');
        // ولا يختار شركةً ليست له
        $far = Company::create(['name_ar' => 'بعيدة', 'status' => 'نشطة']);
        $this->post(route('company.switch'), ['company' => $far->id])->assertForbidden();
    }

    public function test_asking_for_two_is_refused_and_never_narrowed(): void
    {
        $this->actingAs($this->one)->withSession(['hub.company' => $this->a->id]);
        foreach (['company=all', "company={$this->a->id},{$this->b->id}", "company[]={$this->a->id}&company[]={$this->b->id}", "companies={$this->a->id},{$this->b->id}"] as $q) $this->asks($this->get('/m/fin?' . $q));
        // وما سُمّي في الرابط وحدَه يُقرأ هو، ويُسمّى
        $this->get('/m/fin?company=' . $this->b->id)->assertOk()->assertSee('INV-B')->assertDontSee('INV-A')->assertSee('<option value="' . $this->b->id . '" selected', false);
    }

    public function test_a_record_is_read_in_its_own_company(): void
    {
        $this->actingAs($this->one)->withSession(['hub.company' => $this->a->id]);
        $id = FinDocument::where('doc_no', 'INV-B')->value('id');
        $this->get('/m/fin/' . $id)->assertOk()->assertSee('INV-B')->assertSee('<option value="' . $this->b->id . '" selected', false);
        $this->get('/m/fin')->assertDontSee('INV-B');
    }

    public function test_the_phone_and_the_api_answer_the_same(): void
    {
        $H = $this->bearer($this->mobileLogin($this->one)['access_token']);
        foreach (['fin', 'home', 'calendar', 'search?q=INV', 'sync/fin'] as $u) {
            $this->withHeaders($H)->getJson('/api/mobile/v1/' . $u)->assertForbidden()->assertJsonPath('code', 'COMPANY_REQUIRED');
        }
        $this->assertCount(2, $this->getJson('/api/mobile/v1/context')->assertOk()->json('data.companies.items'));
        $this->getJson('/api/mobile/v1/bootstrap')->assertOk()->assertJsonPath('data.feature_flags.one_company', true);
        $r = $this->withHeaders($H + ['X-Lynomia-Company' => $this->a->id])->getJson('/api/mobile/v1/fin')->assertOk()->assertHeader('X-Lynomia-Company', $this->a->id);
        $this->assertSame(['INV-A'], array_column($r->json('data'), 'no'));

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $T = ['Authorization' => 'Bearer ' . $this->apiToken($this->one)];
        $this->withHeaders($T)->getJson('/api/v1/fin')->assertForbidden()->assertJsonPath('code', 'COMPANY_REQUIRED');
        $this->getJson('/api/v1/me')->assertOk();
        $r = $this->withHeaders($T + ['X-Lynomia-Company' => $this->b->id])->getJson('/api/v1/fin')->assertOk();
        $this->assertSame(['INV-B'], array_column($r->json('data'), 'doc_no'));
        // وشركةٌ ليست له كأنها لم تُرسل: يُسأل ولا يُجمع له
        $far = Company::create(['name_ar' => 'بعيدة', 'status' => 'نشطة']);
        $this->withHeaders($T + ['X-Lynomia-Company' => $far->id])->getJson('/api/v1/fin')->assertForbidden();
    }

    public function test_nothing_changes_for_who_combines_or_has_one_company(): void
    {
        $old = $this->person('old@test.local', []);   // دورٌ كُتب قبل الراية
        foreach ([$this->both, $old, $this->owner] as $u) {
            $this->actingAs($u)->get('/m/fin')->assertOk()->assertSee('INV-A')->assertSee('INV-B');
        }
        $this->actingAs($this->person('single@test.local', ['combine' => 0], [$this->a->id]))->get('/m/fin')->assertOk()->assertSee('INV-A')->assertDontSee('INV-B');
        // ولا استعلامَ زائدٌ لمن يجمع
        $this->be($this->both);
        $this->both->load('role');
        \App\Support\Access\CompanyGrants::listed($this->both);
        DB::enableQueryLog();
        $this->assertNull(OneCompany::company());
        $this->assertNull(OneCompany::refuses(request()));
        $this->assertSame([], DB::getQueryLog());
    }

    /** من لا قائمةَ له يرى الكلّ، فيُسأل كغيره. ولوحاتُ المنشأة مغلقةٌ له بسببها */
    public function test_who_sees_every_company_is_asked_too(): void
    {
        $u = $this->person('all@test.local', ['combine' => 0, 'monitor' => 1], []);
        $u->forceFill(['companies' => null])->save();
        $this->asks($this->actingAs($u)->get('/m/fin'));
        $this->withSession(['hub.company' => $this->a->id])->get('/m/fin')->assertOk()->assertSee('INV-A')->assertDontSee('INV-B');
        $this->get('/performance')->assertForbidden()->assertSee('على مستوى المنشأة كلها');
    }

    /** بابٌ لا يعرفه أحد: مغلقٌ على الجمع من يومه، ومن داخله أيضاً */
    public function test_a_door_nobody_listed_does_not_combine(): void
    {
        Route::middleware('web')->get('_new/board', fn () => hub_scope(FinDocument::query(), 'fin')->sum('total'))->name('new.board');
        Route::middleware([])->get('_new/bare', fn () => count(hub_company_ids() ?? ['*', '*']));
        $this->asks($this->actingAs($this->one)->get('/_new/board'));
        $this->assertSame('0', $this->get('/_new/bare')->getContent());
        $this->withSession(['hub.company' => $this->a->id])->get('/_new/board')->assertOk()->assertSee('111');
        $this->assertSame('333', (string) (int) $this->actingAs($this->both)->get('/_new/board')->getContent());
    }

    /** كلُّ شاشةٍ بلا معرّف: لمن لم يختر سؤالٌ أو بابٌ لا رقمَ فيه، ولمن اختار الأولى لا شيءَ من الثانية */
    public function test_no_screen_answers_before_the_choice_or_shows_the_other_company_after_it(): void
    {
        $u = $this->person('wide@test.local', ['combine' => 0, 'monitor' => 1, 'exp' => 1], null, array_fill_keys(array_keys(hub_modules()), ['v' => 1]));
        \App\Models\Project::create(['name' => 'مشروعٌ هناك', 'status' => 'نشط', 'company_id' => $this->b->id]);
        \App\Models\Task::create(['title' => 'مهمّةٌ هناك', 'status' => 'جديدة', 'company_id' => $this->b->id]);
        $urls = array_map(fn ($m) => '/m/' . $m, array_keys(hub_modules()));
        foreach (Route::getRoutes() as $r) {
            if (in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '{') && ! preg_match('#^(api/|_|\.well|login|logout|up$|portal)#', $r->uri())) $urls[] = '/' . ltrim($r->uri(), '/');
        }
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class)->actingAs($u);
        $open = $leaks = [];
        foreach (array_unique($urls) as $url) {
            $r = $this->flushSession()->actingAs($u)->get($url);
            if ($r->status() === 200) $open[] = $url;
            $r = $this->withSession(['hub.company' => $this->a->id])->get($url);
            foreach (['INV-B', 'مشروعٌ هناك', 'مهمّةٌ هناك'] as $x) if (str_contains((string) $r->baseResponse->getContent(), $x)) $leaks[] = "{$url}: {$x}";
        }
        $this->assertSame([], $leaks);
        sort($open);
        // ما لا رقمَ فيه عن شركة: حسابُه ورسائلُه وملفُّه، وصفحاتٌ عامّة
        $this->assertSame(['/conversations', '/conversations/directory', '/dm', '/healthz', '/manifest.webmanifest', '/me', '/me/custody', '/my/security', '/notifications',
            '/notifications/count', '/notifications/mini', '/offline', '/personalize', '/profile', '/pwa-icon.svg', '/stepup', '/verify'], $open);
    }

    /** ما حُسب لشركةٍ ثم حُفظ لا يُعرض باسم الأخرى */
    public function test_a_kept_figure_is_not_shown_under_the_other_company(): void
    {
        $this->actingAs($this->one);
        $keys = [];
        foreach ([$this->a->id, $this->b->id] as $c) {
            $this->get('/m/fin?company=' . $c)->assertOk();
            $keys[] = hub_scope_key('x') . hub_data_stamp(['roles']);
        }
        $this->assertNotSame($keys[0], $keys[1]);
        // وبصمةُ الحقِّ لا تتغيّر بتبديل الشركة، فملفٌّ طُلب في واحدةٍ يُسلَّم
        $mark = AuthorityMark::of($this->one);
        $this->get('/m/fin?company=' . $this->a->id);
        $this->assertSame($mark, AuthorityMark::of($this->one));
    }

    public function test_the_role_screen_writes_the_choice(): void
    {
        $this->actingAs($this->owner)->identityConfirmed();
        $this->post(route('roles.store'), ['name' => 'جديد', 'scope' => 'all', 'flags_submitted' => 1, 'matrix_submitted' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, Role::where('name', 'جديد')->sole()->flags['combine']);
        $old = Role::create(['name' => 'قديم', 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1]]]);
        $this->assertMatchesRegularExpression('~name="flags\[combine\]"[^>]*checked~su', (string) $this->get(route('roles.edit', $old))->getContent());
        $this->put(route('roles.update', $old), ['name' => 'قديم', 'scope' => 'all', 'flags_submitted' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, $old->fresh()->flags['combine']);
        $this->assertArrayHasKey('combine', RoleController::FLAGS);
    }

    public function test_the_migration_gives_it_to_every_role_and_takes_back_only_what_it_gave(): void
    {
        $old = Role::create(['name' => 'قديم', 'scope' => 'all', 'flags' => ['exp' => 1], 'matrix' => []]);
        $m = require database_path('migrations/2027_01_08_000202_give_combine_to_existing_roles.php');
        $m->up();
        $this->assertSame([1, 1], [$old->fresh()->flags['combine'], $old->fresh()->flags['exp']]);
        $this->assertSame(0, $this->one->role->fresh()->flags['combine']);
        $this->assertArrayNotHasKey('combine', (array) $this->owner->role->fresh()->flags);
        $m->down();
        $this->assertSame(['exp' => 1], $old->fresh()->flags);
        $this->assertSame(0, $this->one->role->fresh()->flags['combine']);
    }

    public function test_every_listed_door_exists(): void
    {
        $names = [];
        foreach (Route::getRoutes() as $r) $names[] = $r->getName() ?? $r->methods()[0] . ' ' . $r->uri();
        foreach (config('hub_one_company.free') as $p) {
            $this->assertNotEmpty(array_filter($names, fn ($n) => $n === $p || (str_ends_with($p, '*') && str_starts_with($n, substr($p, 0, -1)))), $p);
        }
        foreach (array_keys(config('hub_one_company.records')) as $n) $this->assertContains($n, $names);
    }

    /** «بوابتي» والشاراتُ على كلِّ صفحةٍ لا تُسأل فيها الشركة: للمختارة وحدَها، وقبل الاختيار لا شيء */
    public function test_no_badge_on_any_page_adds_two_companies(): void
    {
        foreach ([[$this->a, 1], [$this->b, 2]] as [$c, $n]) for ($i = 0; $i < $n; $i++) foreach ([$this->one, $this->both] as $u) {
            \App\Models\Task::create(['title' => 'مهمّةُ ' . $c->name_ar, 'status' => 'جديدة', 'company_id' => $c->id, 'assignee_id' => $u->id, 'due' => now()->subDays(3)->toDateString()]);
        }
        $badge = function (string $url): array {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('~<nav class="tabbar".*?</nav>~s', $html, $m));

            return [preg_match('~بوابتي<span class="nbdg">(\d+)~u', $m[0], $n) ? (int) $n[1] : 0, $html];
        };
        $this->actingAs($this->one);
        foreach (['/me', '/profile', '/notifications', '/my/security'] as $url) {
            $this->flushSession()->actingAs($this->one);
            [$n, $html] = $badge($url);
            $this->assertSame(0, $n, $url);
            $this->assertStringNotContainsString('مهمّةُ', $html);
            foreach ([[$this->a, 1], [$this->b, 2]] as [$c, $want]) {
                $this->withSession(['hub.company' => $c->id]);
                $this->assertSame($want, $badge($url)[0], $url . ' ' . $c->name_ar);
            }
        }
        $this->flushSession()->actingAs($this->one)->get('/me')->assertSee('اختر الشركة من الشريط');
        $this->withSession(['hub.company' => $this->a->id])->get('/me')->assertSee('مهمّةُ شركة النخيل')->assertDontSee('مهمّةُ شركة الصفصاف')->assertDontSee('اختر الشركة من الشريط');
        // ومن يجمع كما كان
        $this->flushSession()->actingAs($this->both);
        $this->assertSame(3, $badge('/profile')[0]);
        $this->get('/me')->assertDontSee('اختر الشركة من الشريط');
    }

    /** والانتهاءاتُ مثلُها، من أيِّ بابٍ قُرئت */
    public function test_the_expiry_count_does_not_add_two_companies(): void
    {
        $u = $this->person('exp@test.local', ['combine' => 0], null, ['tasks' => ['v' => 1]]);
        foreach ([$this->a, $this->b, $this->b] as $i => $c) \App\Models\Task::create(['title' => 'موعد ' . $i, 'status' => 'جديدة', 'company_id' => $c->id, 'due' => now()->addDays(3)->toDateString()]);
        Route::middleware(['web'])->get('_free/n', fn () => hub_expiry_count() . '/' . array_sum(\App\Support\Platform\Workspaces::attentionByModule()))->name('profile.count');
        $this->actingAs($u);
        $this->assertSame('0/0', $this->get('/_free/n')->getContent());
        $this->assertSame('1/1', $this->withSession(['hub.company' => $this->a->id])->get('/_free/n')->getContent());
        $this->assertSame('2/2', $this->withSession(['hub.company' => $this->b->id])->get('/_free/n')->getContent());
    }
}
