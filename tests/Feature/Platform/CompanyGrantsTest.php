<?php

namespace Tests\Feature\Platform;

use App\Http\Controllers\Web\DmController;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\Client;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Employee;
use App\Models\HubNotification;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\CompanyGrants;
use App\Support\Ai\Workforce\Acting;
use App\Support\Security\IdentityRisk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** D-013: شركةٌ بموعد. تُفتح وتُغلق في موعدها بلا مهمّةٍ مجدولة، وانتهاؤها لا يصير «كلَّ الشركات». */
class CompanyGrantsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const WHY = 'يغطّي زميلاً في إجازته';

    private Company $a;

    private Company $b;

    private Client $inA;

    private Client $inB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        $this->inA = Client::create(['name' => 'عميل النخيل', 'company_id' => $this->a->id]);
        $this->inB = Client::create(['name' => 'عميل الصفصاف', 'company_id' => $this->b->id]);
        $this->admin = $this->person('admin@test.local', ['users' => 1]);
    }

    private function person(string $mail, array $flags = [], array $companies = [], array $matrix = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix ?: $all]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies ?: null]);
    }

    private function give(User $to, Company $c, ?Carbon $until = null, ?Carbon $from = null, ?User $by = null, bool $narrow = true): ?string
    {
        return CompanyGrantDesk::give($by ?? $this->admin, $to, [$c->id], $from, $until ?? now()->addDays(3), self::WHY, $narrow);
    }

    // ── الافتراض: سلوكُ اليوم ──

    public function test_without_a_grant_everyone_sees_what_they_saw(): void
    {
        $limited = $this->person('limited@test.local', [], [$this->a->id]);
        $this->assertNull(hub_company_ids($this->owner));
        $this->assertNull(hub_company_ids($this->employee));
        $this->assertSame([$this->a->id], hub_company_ids($limited));
        $this->assertSame('', CompanyGrants::epoch(), 'مفاتيحُ المحفوظ تغيّرت لمن لا منحةَ عنده');
        $this->assertStringStartsWith(':', hub_data_stamp(['roles', 'users']));

        // ومنحةٌ لشخصٍ لا تمسّ غيرَه
        $this->assertNull($this->give($limited, $this->b));
        $this->assertNull(hub_company_ids($this->employee));
        $this->assertNull(hub_company_ids($this->owner));
    }

    // ── الموعد ──

    public function test_a_grant_opens_and_closes_on_time_with_nothing_scheduled(): void
    {
        $u = $this->person('dated@test.local', [], [$this->a->id]);
        $this->assertNull($this->give($u, $this->b, now()->addHours(5), now()->addHour()));
        $u = $u->fresh();

        $this->actingAs($u)->get('/m/clients/' . $this->inB->id)->assertNotFound();
        $this->travel(61)->minutes();
        $this->actingAs($u)->get('/m/clients/' . $this->inB->id)->assertOk();
        $this->actingAs($u)->get('/m/clients')->assertOk()->assertSee('عميل النخيل')->assertSee('عميل الصفصاف');

        $key = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $this->getJson('/api/v1/clients/' . $this->inB->id, $key)->assertOk();
        $phone = $this->bearer($this->mobileLogin($u, 'inst-grant-000001')['access_token']);
        $this->withHeaders($phone)->getJson('/api/mobile/v1/clients/' . $this->inB->id)->assertOk();
        $this->withHeaders($phone)->getJson('/api/mobile/v1/context')->assertOk()->assertJsonPath('data.company_notice', null)->assertJsonPath('data.companies.count', 2);

        $this->travel(4)->hours();
        $this->flushHeaders();
        $this->actingAs($u)->get('/m/clients/' . $this->inB->id)->assertNotFound();
        $this->actingAs($u)->get('/m/clients')->assertOk()->assertSee('عميل النخيل')->assertDontSee('عميل الصفصاف');
        $this->getJson('/api/v1/clients/' . $this->inB->id, $key)->assertNotFound();
        $this->withHeaders($this->bearer($this->mobileLogin($u, 'inst-grant-000002')['access_token']))
            ->getJson('/api/mobile/v1/clients/' . $this->inB->id)->assertNotFound();
        $this->assertSame([$this->a->id], hub_company_ids($u));
    }

    public function test_when_the_only_grant_ends_nothing_is_left_and_never_everything(): void
    {
        $u = $this->person('only@test.local');
        $this->assertNull(hub_company_ids($u));
        $this->assertNull($this->give($u, $this->b, now()->addHour()));
        $this->assertSame([$this->b->id], hub_company_ids($u));

        $this->travel(2)->hours();
        $this->assertSame([], hub_company_ids($u), 'من انتهت منحتُه الوحيدة صار يرى كلَّ الشركات');
        // ومنحةٌ لم تبدأ بعدُ تقيّد كذلك
        $later = $this->person('later@test.local');
        $this->assertNull($this->give($later, $this->b, now()->addDays(9), now()->addDays(5)));
        $this->assertSame([], hub_company_ids($later));
        // والمسحوبة
        $back = $this->person('back@test.local');
        $this->assertNull($this->give($back, $this->b));
        $this->assertNull(CompanyGrantDesk::takeBack($this->admin, UserCompanyGrant::where('user_id', $back->id)->orderBy('id')->firstOrFail(), 'انتهت الحاجة'));
        $this->assertSame([], hub_company_ids($back));
    }

    /** كلُّ شاشةٍ وكلُّ قائمةٍ في الجوال بعين من لا شركةَ له الآن: لا اسمَ من أيّ شركة، ولا عطل */
    public function test_no_screen_reads_an_empty_scope_as_everything(): void
    {
        $marks = [];
        foreach ([$this->a, $this->b] as $i => $co) {
            $p = Project::create(['name' => "علامةُ مشروعٍ $i", 'status' => 'قيد التنفيذ', 'company_id' => $co->id]);
            Task::create(['title' => "علامةُ مهمّةٍ $i", 'status' => 'جديدة', 'company_id' => $co->id, 'project_id' => $p->id, 'due' => now()->toDateString()]);
            Ticket::create(['subject' => "علامةُ تذكرةٍ $i", 'status' => 'جديدة', 'company_id' => $co->id]);
            Asset::create(['name' => "علامةُ أصلٍ $i", 'company_id' => $co->id]);
            Employee::create(['name' => "علامةُ موظفٍ $i", 'status' => 'نشط', 'company_id' => $co->id]);
            Comment::create(['module' => 'feed', 'user_id' => $this->owner->id, 'body' => "علامةُ منشورٍ $i", 'company_id' => $co->id, 'created_at' => now()]);
        }
        $marks = ['علامةُ', 'النخيل', 'الصفصاف'];

        $u = $this->person('empty@test.local', ['audit' => 1, 'monitor' => 1, 'exp' => 1, 'approve' => 1]);
        $this->assertNull($this->give($u, $this->b, now()->addHour()));
        $this->actingAs($u)->get('/m/tasks')->assertOk()->assertSee('علامةُ مهمّةٍ 1')->assertDontSee('علامةُ مهمّةٍ 0');
        $this->travel(2)->hours();

        $seen = 0;
        $bad = [];
        foreach (Route::getRoutes() as $r) {
            $uri = $r->uri();
            if (! in_array('GET', $r->methods(), true) || ! in_array('web', $r->gatherMiddleware(), true)) continue;
            if (preg_match('#^(m/\{module\}|_|up$|healthz|logout|storage|sanctum)#', $uri)) continue;
            if (str_contains($uri, '{')) continue;
            $res = $this->actingAs($u)->get('/' . ltrim($uri, '/'));
            if ($res->getStatusCode() >= 500) $bad[] = $uri . ' → ' . $res->getStatusCode();
            // إشعارُه هو بما مُنح له يبقى في جرسه بعد انتهائه
            $body = str_replace('فُتحت لك «شركة الصفصاف»', '', (string) $res->getContent());
            foreach ($marks as $m) if (($at = mb_strpos($body, $m)) !== false) $bad[] = $uri . ' يعرض «' . $m . '» … ' . trim(preg_replace('/\\s+/u', ' ', strip_tags(mb_substr($body, max(0, $at - 160), 260))));
            $seen++;
        }
        foreach (array_keys(config('hub.modules')) as $m) {
            $res = $this->actingAs($u)->get('/m/' . $m);
            if ($res->getStatusCode() >= 500) $bad[] = "m/$m → " . $res->getStatusCode();
            foreach ($marks as $k) if (str_contains((string) $res->getContent(), $k)) $bad[] = "m/$m يعرض «$k»";
        }
        $this->assertSame([], $bad);
        $this->assertGreaterThan(60, $seen, 'المسحُ لم يمرّ على الشاشات');

        // ويُقال له لماذا، في الويب والجوال، ولا يُقال لغيره
        $this->actingAs($u)->get('/m/tasks')->assertSee(CompanyGrants::NONE);
        $this->actingAs($this->employee)->get('/m/tasks')->assertDontSee(CompanyGrants::NONE);
        $this->withHeaders($this->bearer($this->mobileLogin($u, 'inst-grant-000003')['access_token']))->getJson('/api/mobile/v1/context')
            ->assertOk()->assertJsonPath('data.company_notice', CompanyGrants::NONE)->assertJsonPath('data.companies.count', 0);
    }

    // ── من يمنح، ولمن، وإلى متى ──

    public function test_only_who_manages_users_gives_and_only_what_they_see(): void
    {
        $u = $this->person('to@test.local', [], [$this->a->id]);
        $this->assertSame('not_yours', $this->give($u, $this->b, by: $this->employee));
        $this->actingAs($this->employee)->post(route('users.grants.store', $u), ['company_ids' => [$this->b->id], 'ends_on' => now()->addDay()->toDateString(), 'reason' => self::WHY])->assertForbidden();
        $this->assertSame('own_account', $this->give($this->admin, $this->b));
        $this->assertSame('owner_account', $this->give($this->owner, $this->b));
        $client = $this->person('client@test.local');
        $client->forceFill(['account_type' => 'client'])->save();
        $this->assertSame('client_account', $this->give($client, $this->b));
        $off = $this->person('off@test.local');
        $off->forceFill(['status' => 'موقوف'])->save();
        $this->assertSame('account_off', $this->give($off, $this->b));

        // مديرُ مستخدمين مقيَّدٌ بالنخيل: لا يمنح الصفصاف، والمجهولةُ بالجواب نفسه
        $half = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $this->assertSame('company_unseen', $this->give($u, $this->b, by: $half));
        $this->assertSame('company_unseen', CompanyGrantDesk::give($half, $u, ['لا-وجود-لها'], null, now()->addDay(), self::WHY));
        $this->assertSame(0, UserCompanyGrant::count());

        // ومن هي له بموعدٍ لا يمنحها إلى ما بعده
        $this->assertNull($this->give($half, $this->b, now()->addDays(4)));
        $this->assertSame('longer_than_yours', $this->give($u, $this->b, now()->addDays(5), by: $half));
        $this->assertNull($this->give($u, $this->b, now()->addDays(4), by: $half));
        $this->assertSame([$this->a->id, $this->b->id], hub_company_ids($u));
    }

    public function test_the_dates_and_the_reason_are_required_and_make_sense(): void
    {
        $u = $this->person('to@test.local', [], [$this->a->id]);
        $try = fn (?Carbon $from, Carbon $until, string $why = self::WHY, array $co = []) => CompanyGrantDesk::give($this->admin, $u, $co ?: [$this->b->id], $from, $until, $why);
        $this->assertSame('reason_short', $try(null, now()->addDay(), 'قصير'));
        $this->assertSame('end_passed', $try(null, now()->subMinute()));
        $this->assertSame('end_first', $try(now()->addDays(3), now()->addDays(2)));
        $this->assertSame('start_passed', $try(now()->subDays(2), now()->addDays(2)));
        $this->assertSame('has_it', $try(null, now()->addDay(), self::WHY, [$this->a->id]));
        $this->assertSame('no_company', CompanyGrantDesk::give($this->admin, $u, [], null, now()->addDay(), self::WHY));
        $this->assertSame(0, UserCompanyGrant::count());
    }

    public function test_a_grant_never_narrows_an_account_unless_that_is_said(): void
    {
        $this->assertSame('would_narrow', $this->give($this->employee, $this->b, narrow: false));
        $this->assertNull(hub_company_ids($this->employee));
        $this->actingAs($this->admin)->from('/admin/users')->post(route('users.grants.store', $this->employee), [
            'company_ids' => [$this->b->id], 'ends_on' => now()->addDay()->toDateString(), 'reason' => self::WHY,
        ])->assertSessionHasErrors('narrow', null, 'grants');
        $this->assertSame(0, UserCompanyGrant::count());
    }

    public function test_a_newer_grant_takes_the_place_of_the_standing_one(): void
    {
        $u = $this->person('to@test.local', [], [$this->a->id]);
        $this->assertNull($this->give($u, $this->b, now()->addDays(2)));
        $this->assertSame('given_then', $this->give($u, $this->b, now()->addDays(9), now()->addDay()));
        $this->assertNull($this->give($u, $this->b, now()->addDays(9)));
        $all = UserCompanyGrant::where('user_id', $u->id)->orderBy('ends_at')->get();
        $this->assertCount(2, $all);
        $this->assertNotNull($all[0]->revoked_at, 'بقيت المنحتان قائمتين');
        $this->assertNull($all[1]->revoked_at);
        $this->travel(5)->days();
        $this->assertSame([$this->a->id, $this->b->id], hub_company_ids($u));
    }

    public function test_it_is_taken_back_with_a_reason_and_everything_is_on_record(): void
    {
        $u = $this->person('to@test.local', [], [$this->a->id]);
        $this->actingAs($this->admin)->post(route('users.grants.store', $u), [
            'company_ids' => [$this->b->id], 'ends_on' => now()->addDays(3)->toDateString(), 'reason' => self::WHY,
        ])->assertSessionHasNoErrors()->assertRedirect(route('users.edit', $u) . '#grants');
        $g = UserCompanyGrant::where('user_id', $u->id)->orderBy('id')->firstOrFail();
        $this->assertSame([(string) $this->admin->id, self::WHY], [$g->granted_by, $g->reason]);
        $this->assertSame('23:59:59', $g->ends_at->format('H:i:s'), 'النهايةُ نهايةُ اليوم لا أوّلُه');
        $this->actingAs($u->fresh())->get('/m/clients/' . $this->inB->id)->assertOk();

        $this->actingAs($this->admin)->post(route('users.grants.takeback', [$u, $g->id]))->assertSessionHasErrors('take_back_reason', null, 'grants');
        $this->actingAs($u->fresh())->post(route('users.grants.takeback', [$u, $g->id]), ['take_back_reason' => 'لا'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('users.grants.takeback', [$u, $g->id]), ['take_back_reason' => 'عاد الزميل'])->assertSessionHasNoErrors();
        $this->actingAs($u->fresh())->get('/m/clients/' . $this->inB->id)->assertNotFound();
        $this->assertSame('ended', CompanyGrantDesk::takeBack($this->admin, $g->fresh(), 'مرةً أخرى'));

        foreach ([CompanyGrantDesk::GIVEN, CompanyGrantDesk::TAKEN_BACK] as $act) {
            $e = AuditEntry::where('action', $act)->orderBy('id')->get();
            $this->assertCount(1, $e, $act);
            $this->assertSame([(string) $this->admin->id, (string) $u->id], [(string) $e[0]->user_id, (string) $e[0]->record_id]);
            $this->assertSame('PERMISSION_CHANGED', $e[0]->category, 'تغييرُ وصولٍ لا يظهر في السجلّ الأمنيّ');
        }
        $this->assertSame(2, HubNotification::where('user_id', $u->id)->where('kind', 'security')->count());
    }

    public function test_the_page_names_no_company_its_reader_does_not_see(): void
    {
        $u = $this->person('to@test.local', [], [$this->a->id]);
        $this->assertNull($this->give($u, $this->b));
        $half = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $g = UserCompanyGrant::where('user_id', $u->id)->orderBy('id')->firstOrFail();

        $html = (string) $this->actingAs($half)->get(route('users.edit', $u))->assertOk()->getContent();
        $part = substr($html, (int) strpos($html, 'id="grants"'));
        $this->assertStringContainsString('منحٌ أخرى لشركاتٍ خارج نطاقك: 1', $part);
        $this->assertStringNotContainsString('الصفصاف', $part);
        $this->actingAs($half)->post(route('users.grants.takeback', [$u, $g->id]), ['take_back_reason' => 'أغلقها'])->assertNotFound();
        $this->assertNull($g->fresh()->revoked_at);

        $whole = (string) $this->actingAs($this->admin)->get(route('users.edit', $u))->assertOk()->getContent();
        $this->assertStringContainsString('الصفصاف', substr($whole, (int) strpos($whole, 'id="grants"')));
        $this->assertStringContainsString(self::WHY, $whole);
        // ولا قسمَ في حساب مالك
        $this->assertStringNotContainsString('id="grants"', (string) $this->actingAs($this->owner)->get(route('users.edit', $this->owner))->getContent());
    }

    public function test_the_limit_is_lifted_by_who_is_not_limited_and_not_by_itself(): void
    {
        $u = $this->person('only@test.local');
        $this->assertNull($this->give($u, $this->b, now()->addHour()));
        $this->assertSame('still_open', CompanyGrantDesk::lift($this->admin, $u, self::WHY));
        $this->travel(2)->hours();
        $half = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $this->assertSame('only_unlimited', CompanyGrantDesk::lift($half, $u, self::WHY));
        $this->assertSame([], hub_company_ids($u));
        $this->actingAs($this->admin)->post(route('users.grants.lift', $u), ['reason' => 'عُيّن على المجموعة كلِّها'])->assertSessionHasNoErrors();
        $this->assertNull(hub_company_ids($u));
        $this->assertSame(1, AuditEntry::where('action', CompanyGrantDesk::LIFTED)->where('record_id', $u->id)->count());
    }

    // ── منحةٌ مؤقتة لا تلد دائماً ──

    public function test_what_is_held_for_a_while_is_not_handed_on_for_good(): void
    {
        $half = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $this->assertNull($this->give($half, $this->b));
        $role = $this->person('x@test.local')->role_id;
        $new = ['name' => 'جديد', 'email' => 'new@test.local', 'role_id' => $this->viewer->role_id, 'status' => 'نشط', 'password' => 'Secret!2026x#', 'password_confirmation' => 'Secret!2026x#'];
        $this->actingAs($half)->post(route('users.store'), $new + ['companies' => [$this->b->id]]);
        $this->assertSame([$this->a->id], (array) User::where('email', 'new@test.local')->orderBy('id')->firstOrFail()->companies);

        // ومن هي له سلفاً لا تسقط عنه بحفظ هاتفه
        $both = $this->person('both@test.local', [], [$this->a->id, $this->b->id]);
        $both->forceFill(['role_id' => $this->viewer->role_id])->save();
        $save = ['name' => $both->name, 'email' => $both->email, 'role_id' => $both->role_id, 'status' => 'نشط', 'phone' => '9', 'companies' => [$this->a->id, $this->b->id]];
        $this->actingAs($half)->put(route('users.update', $both), $save)->assertSessionHasNoErrors();
        $this->assertSame([$this->a->id, $this->b->id], (array) $both->fresh()->companies);

        // ومن لا شركةَ له على الدوام لا يفتح حساباً بلا قيد، ولا يغيّر قيدَ غيره
        $only = $this->person('only@test.local', ['users' => 1]);
        $this->assertNull($this->give($only, $this->b));
        $this->actingAs($only)->post(route('users.store'), ['email' => 'free@test.local'] + $new)->assertForbidden();
        $this->assertFalse(User::where('email', 'free@test.local')->exists());
        $this->actingAs($only)->put(route('users.update', $both), ['companies' => []] + $save)->assertSessionHasNoErrors();
        $this->assertSame([$this->a->id, $this->b->id], (array) $both->fresh()->companies);
    }

    /** عيبٌ كان قائماً: حسابٌ يفتحه مقيَّدٌ من ملف موظف كان يولد بلا قيد، وكلمتُه المؤقتة تُعرض على فاتحه */
    public function test_an_account_opened_from_a_staff_file_keeps_within_its_opener(): void
    {
        $hr = $this->person('hr@test.local', ['users' => 1], [$this->a->id]);
        $emp = Employee::create(['name' => 'موظف جديد', 'status' => 'نشط', 'email' => 'fresh@test.local', 'company_id' => $this->a->id]);
        $this->actingAs($hr);
        $r = \App\Support\Workforce\Staff::makeAccountResult($emp, (string) $this->viewer->role_id, $hr);
        $this->assertSame('created', $r['outcome']);
        $this->assertSame([$this->a->id], hub_company_ids($r['user']->fresh()), 'مقيَّدٌ فتح حساباً يرى كلَّ الشركات');

        $emp2 = Employee::create(['name' => 'ثانٍ', 'status' => 'نشط', 'email' => 'fresh2@test.local', 'company_id' => $this->a->id]);
        $this->actingAs($this->admin);
        $this->assertNull(hub_company_ids(\App\Support\Workforce\Staff::makeAccountResult($emp2, (string) $this->viewer->role_id, $this->admin)['user']->fresh()));
    }

    // ── القرّاء ──

    public function test_who_has_no_company_now_writes_nothing_everyone_would_read(): void
    {
        $u = $this->person('empty@test.local');
        $this->assertNull($this->give($u, $this->b, now()->addHour()));
        $this->travel(2)->hours();
        $this->actingAs($u);
        $this->post('/comments', ['module' => 'feed', 'body' => 'منشورٌ بلا شركة'])->assertForbidden();
        $this->assertFalse(Comment::where('body', 'منشورٌ بلا شركة')->exists());
        $this->post('/m/tasks', ['title' => 'مهمّةٌ بلا شركة', 'status' => 'جديدة']);
        $this->assertFalse(Task::where('title', 'مهمّةٌ بلا شركة')->exists());
        $this->post(route('inventory.freeze'))->assertForbidden();
        try {
            \App\Support\Collaboration\ChannelService::create($u, ['title' => 'قناةٌ بلا شركة']);
            $this->fail('أُنشئت قناةٌ بلا شركة');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(0, Conversation::where('title', 'قناةٌ بلا شركة')->count());

        // ويبقى له أن يراسل الإدارة، لا موظفَ شركةٍ خرج منها
        $inside = $this->person('inside@test.local', [], [$this->b->id]);
        $this->assertTrue(DmController::dmReachable($this->owner, $u));
        $this->assertNull(DmController::deriveDmCompany($u, $this->owner));
        $this->assertFalse(DmController::dmReachable($inside, $u));
    }

    public function test_security_screens_place_a_dated_account_in_its_companies(): void
    {
        $watch = $this->person('watch@test.local', ['monitor' => 1], [$this->a->id]);
        $there = $this->person('there@test.local');
        $this->assertNull($this->give($there, $this->b));
        $ids = array_column(IdentityRisk::map(hub_company_ids($watch)), 'id');
        $this->assertNotContains((string) $there->id, array_map('strval', $ids), 'حسابٌ لشركةٍ أخرى ظهر لمراقبٍ مقيَّد');
        $this->assertContains((string) $this->employee->id, array_map('strval', $ids));
        $row = collect(IdentityRisk::map())->firstWhere('id', $there->id);
        $this->assertFalse($row['wide']);
    }

    /** الموظفُ الرقميّ يعمل بإذن صاحبه في شركةٍ واحدة، فلا تتّسع هويّتُه بمنحة صاحبه */
    public function test_an_identity_in_memory_is_not_widened(): void
    {
        $u = $this->person('boss@test.local', [], [$this->a->id]);
        $this->assertNull($this->give($u, $this->b));
        $this->assertSame([$this->a->id], hub_company_ids(Acting::identity($u, (string) $this->a->id, [])));
    }

    // ── الكلفةُ والمحفوظ ──

    public function test_one_query_serves_the_whole_request(): void
    {
        $people = [$this->person('p1@test.local', [], [$this->a->id]), $this->person('p2@test.local'), $this->employee];
        $this->assertNull($this->give($people[0], $this->b));
        $this->assertNull($this->give($people[1], $this->b));
        CompanyGrants::forget();
        $n = 0;
        DB::listen(function ($q) use (&$n) { if (str_contains($q->sql, 'user_company_grants')) $n++; });
        for ($i = 0; $i < 100; $i++) foreach ($people as $p) hub_company_ids($p);
        $this->assertSame(1, $n);
    }

    public function test_a_long_running_process_does_not_keep_an_old_answer(): void
    {
        $u = $this->person('to@test.local', [], [$this->a->id]);
        $this->assertNull($this->give($u, $this->b, now()->addSeconds(30)));
        $this->assertSame([$this->a->id, $this->b->id], hub_company_ids($u));
        $this->travel(31)->seconds();
        $this->assertSame([$this->a->id], hub_company_ids($u), 'انتهت والعمليّةُ نفسُها ما زالت تراها');

        // سحبٌ من عمليّةٍ أخرى: يُرى مع العمل التالي، وبعد دقيقةٍ على الأكثر في عملٍ واحدٍ طويل
        $this->assertNull($this->give($u, $this->b, now()->addDay()));
        $this->assertCount(2, hub_company_ids($u));
        DB::table('user_company_grants')->where('user_id', $u->id)->update(['revoked_at' => now()]);
        $this->travel(61)->seconds();
        $this->assertSame([$this->a->id], hub_company_ids($u));
        DB::table('user_company_grants')->where('user_id', $u->id)->update(['revoked_at' => null]);
        app()->forgetScopedInstances();
        $this->assertCount(2, hub_company_ids($u), 'النسخةُ لا تُنسى مع العمل التالي في الطابور');
    }

    public function test_a_screen_kept_from_before_the_end_is_not_served_after_it(): void
    {
        $u = $this->person('kept@test.local', [], [$this->a->id]);
        $due = now()->startOfMonth()->addDays(14)->toDateString();
        Task::create(['title' => 'مهمّةُ الصفصاف المحفوظة', 'status' => 'جديدة', 'company_id' => $this->b->id, 'due' => $due]);
        $this->assertNull($this->give($u, $this->b, now()->addMinute()));
        Cache::flush();
        $this->actingAs($u)->get('/calendar')->assertOk()->assertSee('مهمّةُ الصفصاف المحفوظة');
        $before = hub_scope_key('أيُّ شاشة');
        $this->travel(62)->seconds();
        $this->actingAs($u)->get('/calendar')->assertOk()->assertDontSee('مهمّةُ الصفصاف المحفوظة');
        $this->assertNotSame($before, hub_scope_key('أيُّ شاشة'));
    }

    public function test_the_backup_keeps_them(): void
    {
        $this->assertContains('user_company_grants', (new \ReflectionClassConstant(\App\Console\Commands\HubBackup::class, 'RAW_TABLES'))->getValue());
    }
}
