<?php

namespace Tests\Feature\Platform;

use App\Models\Company;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyReach;
use App\Support\Platform\SchemaCache;
use App\Support\Security\SecurityPosture;
use App\Support\Workforce\Staff;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** D-012: حسابٌ جديد بلا شركاتٍ لا يرى سجلاً، والقائمُ لا يتغيّر ما يراه يومَ الترقية. و«كلُّ الشركات» تُقال ولا تُفهم من فراغ. */
class CompanyReachTest extends TestCase
{
    private Company $a;

    private Company $b;

    private Role $role;

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        foreach ([[$this->a, 'INV-A'], [$this->b, 'INV-B']] as [$c, $no]) {
            FinDocument::create(['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'partner' => 'طرف', 'date' => now()->toDateString(), 'total' => 5, 'amount' => 5, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'KWD', 'company_id' => $c->id]);
        }
        $this->role = Role::create(['name' => 'قارئ', 'scope' => 'all', 'flags' => ['combine' => 1], 'matrix' => ['fin' => ['v' => 1]]]);
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $f) @unlink($f);
        parent::tearDown();
    }

    /** @param array<string, mixed> $more */
    private function person(string $mail, array $more = [], ?Role $role = null): User
    {
        return User::create($more + ['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => ($role ?? $this->role)->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function manager(string $mail, ?array $companies): User
    {
        $role = Role::create(['name' => 'مدير ' . $mail, 'scope' => 'all', 'flags' => ['users' => 1, 'combine' => 1], 'matrix' => ['fin' => ['v' => 1]]]);

        return $this->person($mail, ['companies' => $companies, 'company_reach' => $companies ? 'listed' : 'all'], $role);
    }

    /** @return array<string, mixed> */
    private function form(string $mail, array $more = []): array
    {
        return $more + ['name' => 'جديد', 'email' => $mail, 'role_id' => $this->role->id, 'status' => 'نشط', 'password' => 'Str0ng!Pass2026'];
    }

    /** ما يغيّره الترحيلُ في صفوفٍ كُتبت قبله */
    private function upgrade(): void
    {
        $m = require database_path('migrations/2027_01_08_000203_add_company_reach_to_users.php');
        Schema::table('users', fn ($t) => $t->dropColumn(['company_reach', 'company_reach_at', 'company_reach_by', 'company_reach_ok_at', 'company_reach_ok_by']));
        SchemaCache::flush();
        $m->up();
        SchemaCache::flush();
    }

    public function test_nobody_sees_more_or_less_on_the_day_of_the_upgrade(): void
    {
        $seen = [];
        foreach ([null, [], [''], [$this->a->id], [$this->a->id, $this->b->id]] as $i => $list) {
            $u = $this->person("old{$i}@test.local");
            DB::table('users')->where('id', $u->id)->update(['companies' => $list === null ? null : json_encode($list), 'company_reach' => null]);
            $seen[$u->id] = hub_company_ids($u->fresh());
        }
        $this->upgrade();
        foreach ($seen as $id => $was) $this->assertSame($was, hub_company_ids(User::find($id)));
        $this->assertSame(['all', 'all', 'all', 'listed', 'listed'], array_map(fn ($id) => User::find($id)->company_reach, array_keys($seen)));
        // ولم يكتبها أحد، فلا تُنسب إلى أحدٍ ولا تُعدّ مؤكَّدة
        $this->assertSame(0, DB::table('users')->whereNotNull('company_reach_at')->orWhereNotNull('company_reach_ok_at')->count());
    }

    public function test_the_code_before_its_migration_works_as_it_did(): void
    {
        $wide = $this->person('wide@test.local');
        Schema::table('users', fn ($t) => $t->dropColumn(['company_reach', 'company_reach_at', 'company_reach_by', 'company_reach_ok_at', 'company_reach_ok_by']));
        SchemaCache::flush();
        $this->assertNull(hub_company_ids($wide->fresh()));
        $this->actingAs($this->owner)->identityConfirmed();
        $this->get(route('users.create'))->assertOk()->assertDontSee('name="company_reach"', false);
        $this->post(route('users.store'), $this->form('pre@test.local', ['company_reach' => 'listed', 'companies' => [$this->a->id]]))->assertSessionHasNoErrors();
        $this->assertSame([$this->a->id], hub_company_ids(User::where('email', 'pre@test.local')->first()));
        $this->get(route('users.wide'))->assertNotFound();
        $this->assertNotContains('reach_all', array_column(SecurityPosture::checks(), 'key'));
        (require database_path('migrations/2027_01_08_000203_add_company_reach_to_users.php'))->up();
        SchemaCache::flush();
    }

    public function test_a_new_account_without_companies_sees_nothing_and_is_told_why(): void
    {
        $this->actingAs($this->owner)->identityConfirmed();
        $this->get(route('users.create'))->assertOk()->assertSee('name="company_reach"', false);
        // لم يقل شيئاً، ثم قال «محددة» بلا اختيار، ثم «الكلّ»، ثم واحدة
        foreach (['none@t.local' => [], 'listed@t.local' => ['company_reach' => 'listed']] as $mail => $more) {
            $this->post(route('users.store'), $this->form($mail, $more))->assertSessionHasNoErrors();
            $u = User::where('email', $mail)->first();
            $this->assertSame([], hub_company_ids($u));
            $this->assertSame('listed', $u->company_reach);
        }
        $this->post(route('users.store'), $this->form('all@t.local', ['company_reach' => 'all', 'companies' => [$this->a->id]]))->assertSessionHasNoErrors();
        $this->assertNull(hub_company_ids($all = User::where('email', 'all@t.local')->first()));
        $this->assertSame([], (array) $all->companies);
        $this->post(route('users.store'), $this->form('bad@t.local', ['company_reach' => 'every']))->assertSessionHasErrors('company_reach');

        $this->role->update(['matrix' => ['fin' => ['v' => 1, 'a' => 1]]]);
        $u = User::where('email', 'none@t.local')->first();
        $u->forceFill(['must_change_password' => false])->save();
        $this->actingAs($u)->get('/m/fin')->assertOk()->assertDontSee('INV-A')->assertDontSee('INV-B')->assertSee('لم تُحدَّد لحسابك شركةٌ بعد')
            ->assertDontSee(route('m.create', 'fin'))->assertDontSee(route('m.import', 'fin'));   // ولا زرَّ يُردّ عليه
        $this->assertTrue(hub_can($u, 'fin', 'a'), 'دورُه يضيف');
        $this->get('/m/fin/board')->assertOk()->assertDontSee(route('m.create', 'fin'));
        $this->actingAs($all->fresh()->forceFill(['must_change_password' => false]))->get('/m/fin')->assertOk()->assertSee('INV-A')->assertSee('INV-B')->assertSee(route('m.create', 'fin'));
    }

    /** ما يعمل به النظامُ خارج الاختبارات: من لم يُكتب له شيءٌ مغلق، ومن كُتب له يبقى ما كُتب */
    public function test_an_account_opened_in_code_without_a_word_is_closed(): void
    {
        $this->assertSame('listed', (new \ReflectionClass(CompanyReach::class))->getDefaultProperties()['unstated']);
        CompanyReach::$unstated = CompanyReach::LISTED;
        $none = $this->person('said-nothing@test.local');
        $this->assertSame(['listed', []], [$none->fresh()->company_reach, hub_company_ids($none->fresh())]);
        $this->assertSame([], hub_company_ids($this->person('null@test.local', ['company_reach' => null, 'companies' => null])->fresh()));
        $this->assertSame([$this->a->id], hub_company_ids($this->person('one@test.local', ['companies' => [$this->a->id]])->fresh()));
        $this->assertNull(hub_company_ids($this->person('all@test.local', ['company_reach' => 'all'])->fresh()));
        // وصفٌّ قائمٌ بلا نطاقٍ يُقرأ كما كان، ولو حُفظ فيه غيرُه
        DB::table('users')->where('id', $none->id)->update(['company_reach' => null]);
        $old = $none->fresh();
        $old->update(['name' => 'اسمٌ آخر']);
        $this->assertNull(hub_company_ids($old->fresh()));
    }

    public function test_who_does_not_see_all_cannot_grant_all(): void
    {
        $m = $this->manager('half@test.local', [$this->a->id]);
        $this->actingAs($m)->identityConfirmed();
        $this->post(route('users.store'), $this->form('x@t.local', ['company_reach' => 'all']))->assertForbidden();
        $this->assertFalse(User::where('email', 'x@t.local')->exists());
        $mine = $this->person('mine@test.local', ['companies' => [$this->a->id]]);
        $save = ['name' => $mine->name, 'email' => $mine->email, 'role_id' => $mine->role_id, 'status' => 'نشط'];
        $this->put(route('users.update', $mine), $save + ['company_reach' => 'all'])->assertForbidden();
        $this->assertSame([$this->a->id], hub_company_ids($mine->fresh()));
        // ولا لنفسه
        $this->put(route('users.update', $m), ['name' => $m->name, 'status' => 'نشط', 'company_reach' => 'all'])->assertForbidden();
        $this->get(route('users.create'))->assertOk()->assertDontSee('name="company_reach"', false);

        // ومن يرى الكلَّ وليس مالكاً لا يوسّع نفسَه بعد أن حُصر، ولا يغيّرها لحسابٍ أقوى منه
        $wide = $this->manager('wide@test.local', null);
        $strong = $this->person('strong@test.local', ['companies' => [$this->a->id]], Role::create(['name' => 'أقوى', 'scope' => 'all', 'flags' => ['audit' => 1], 'matrix' => ['clients' => ['v' => 1, 'd' => 1]]]));
        $this->actingAs($wide)->identityConfirmed();
        $this->put(route('users.update', $strong), ['name' => $strong->name, 'email' => $strong->email, 'role_id' => $strong->role_id, 'status' => 'نشط', 'company_reach' => 'all', 'companies' => [$this->a->id]])->assertForbidden();
        $this->assertSame([$this->a->id], hub_company_ids($strong->fresh()));
    }

    public function test_an_emptied_list_is_not_all_and_all_is_said(): void
    {
        $u = $this->person('list@test.local', ['companies' => [$this->a->id]]);
        $save = ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'status' => 'نشط'];
        $this->actingAs($this->owner)->identityConfirmed();
        $this->put(route('users.update', $u), $save)->assertSessionHasNoErrors();
        $this->assertSame([], hub_company_ids($u->fresh()));
        $this->put(route('users.update', $u), $save + ['company_reach' => 'all'])->assertSessionHasNoErrors();
        $this->assertNull(hub_company_ids($u->fresh()));
        $this->put(route('users.update', $u), $save + ['company_reach' => 'listed', 'companies' => [$this->b->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->b->id], hub_company_ids($u->fresh()));

        // وأيُّ بابٍ آخر يُفرغها، وقائمةٌ مع «الكلّ»: الأضيقُ هو النافذ
        $u->fresh()->update(['companies' => []]);
        $this->assertSame([], hub_company_ids($u->fresh()));
        DB::table('users')->where('id', $u->id)->update(['company_reach' => 'all', 'companies' => json_encode([$this->a->id])]);
        $this->assertSame([$this->a->id], hub_company_ids($u->fresh()));
    }

    /** قراءةٌ ناقصةٌ للحساب لا تجعل «لا شركة» كلَّها */
    public function test_an_account_read_without_the_column_is_still_closed(): void
    {
        $u = $this->person('part@test.local', ['company_reach' => 'listed']);
        $this->assertSame([], hub_company_ids(User::query()->whereKey($u->id)->first(['id', 'companies', 'role_id'])));
        $told = hub_ack_targets('policies', \App\Models\Policy::create(['title' => 'سياسة', 'company_id' => $this->a->id]));
        $this->assertNotContains($u->id, $told);
        $this->assertContains($this->owner->id, $told);
    }

    public function test_every_door_that_opens_an_account_says_which_companies(): void
    {
        $found = [];
        foreach ([app_path(), database_path('seeders')] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->getExtension() !== 'php') continue;
                $src = (string) file_get_contents($f->getPathname());
                if (! preg_match_all('/\bUser::(?:query\(\)->)?(?:create|forceCreate|firstOrCreate|updateOrCreate|insert)\((.{0,1200})|DB::table\(\'users\'\)->(?:insert|upsert|updateOrInsert)\w*\((.{0,1200})/s', $src, $m, PREG_OFFSET_CAPTURE)) continue;
                foreach ($m[0] as [$call]) $found[basename($f->getPathname())] = str_contains($call, 'company_reach') || (str_contains($call, 'User::create($data)') && str_contains($src, "\$data['company_reach'] = "));
            }
        }
        ksort($found);
        $this->assertSame(['AccountActivation.php' => true, 'AdviserAccount.php' => true, 'CoreSeeder.php' => true, 'DemoCompanySeeder.php' => true, 'Staff.php' => true, 'UserController.php' => true], $found);

        // ومن ملفِّ موظف: شركتُه وحدَها، وبلا شركةٍ فلا شيء
        $this->actingAs($this->owner);
        foreach ([[$this->a->id, [$this->a->id]], [null, []]] as $i => [$company, $sees]) {
            $e = Employee::create(['name' => 'موظف', 'status' => 'نشط', 'email' => "e{$i}@test.local", 'company_id' => $company]);
            $this->assertSame($sees, hub_company_ids(Staff::makeAccountResult($e, (string) $this->role->id, $this->owner)['user']->fresh()));
        }
        // والاستيرادُ والوحداتُ وواجهةُ التكامل والجوال لا تفتح حساباً
        $this->get('/m/users/create')->assertNotFound();
        $this->get('/m/users/import')->assertNotFound();
        $this->post('/m/users', $this->form('z@t.local'))->assertNotFound();
        $this->assertFalse(User::where('email', 'z@t.local')->exists());
    }

    public function test_the_owner_sees_who_sees_all_and_confirms_or_limits(): void
    {
        $old = $this->person('old@test.local', ['name' => 'سالم القديم']);
        DB::table('users')->where('id', $old->id)->update(['company_reach' => 'all']);
        $this->person('one@test.local', ['name' => 'سعاد المحصورة', 'companies' => [$this->a->id]]);
        $m = $this->manager('wide@test.local', null);

        $row = collect(SecurityPosture::checks())->firstWhere('key', 'reach_all');
        $n = CompanyReach::waiting();
        $this->assertSame(['wn', $n], [$row['tone'], $row['n']]);

        foreach ([$m, $old] as $who) {
            $this->actingAs($who)->get(route('users.wide'))->assertForbidden();
            $this->post(route('users.wide.confirm', $old))->assertForbidden();
        }
        // حقٌّ ثم هويّةٌ ثم كتابة
        $this->actingAs($this->owner)->post(route('users.wide.confirm', $old))->assertRedirect();
        $this->assertNull($old->fresh()->company_reach_ok_at);

        $this->actingAs($this->owner)->identityConfirmed();
        $this->get(route('users.wide'))->assertOk()->assertSee('سالم القديم')->assertDontSee('سعاد المحصورة')->assertSee('ولم يُسجَّل من قرّر ذلك');
        $this->post(route('users.wide.confirm', $old))->assertRedirect(route('users.wide'));
        $this->assertSame($this->owner->id, $old->fresh()->company_reach_ok_by);
        $this->assertNull(hub_company_ids($old->fresh()));
        $this->assertSame($n - 1, CompanyReach::waiting());
        $this->assertDatabaseHas('audits', ['action' => CompanyReach::CONFIRMED, 'module' => 'users', 'record_id' => $old->id]);

        // حُصر بين فتح الصفحة والضغط: لا يعود يرى الكلّ
        $m->update(['companies' => [$this->a->id]]);
        $this->post(route('users.wide.confirm', $m))->assertSessionHas('err');
        $this->assertSame([$this->a->id], hub_company_ids($m->fresh()));

        // وما منحه مديرُ مستخدمين ينتظر مالكاً، وما كتبه مالكٌ مؤكَّد
        $this->actingAs($boss = $this->manager('boss@test.local', null))->identityConfirmed();
        $this->post(route('users.store'), $this->form('given@t.local', ['company_reach' => 'all']))->assertSessionHasNoErrors();
        $g = User::where('email', 'given@t.local')->first();
        $this->assertSame([$boss->id, null], [$g->company_reach_by, $g->company_reach_ok_at]);
        $this->actingAs($this->owner)->identityConfirmed();
        $this->post(route('users.store'), $this->form('own@t.local', ['company_reach' => 'all']))->assertSessionHasNoErrors();
        $this->assertNotNull(User::where('email', 'own@t.local')->first()->company_reach_ok_at);
    }

    /** نسخةٌ من بعد العمود تعيده، ونسخةٌ أقدمُ منه تعيد ما كان يُرى يومَها ولو تغيّر بعدها */
    public function test_a_backup_brings_back_what_was_seen_that_day(): void
    {
        $none = $this->person('none@test.local', ['company_reach' => 'listed']);
        $all = $this->person('all@test.local', ['company_reach' => 'all']);
        $one = $this->person('one@test.local', ['companies' => [$this->a->id]]);
        $file = $this->backup();
        foreach ([$none, $all] as $u) $u->forceFill(['company_reach' => 'all', 'companies' => [$this->b->id]])->save();
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $file]));
        $this->assertSame([[], null, [$this->a->id]], array_map(fn (User $u) => hub_company_ids($u->fresh()), [$none, $all, $one]));

        // والأقدم: بلا العمود
        $db = json_decode((string) file_get_contents($file), true);
        $gone = ['company_reach', 'company_reach_at', 'company_reach_by', 'company_reach_ok_at', 'company_reach_ok_by'];
        $db['_meta']['columns']['users'] = array_values(array_diff($db['_meta']['columns']['users'], $gone));
        foreach ($db['users'] as &$u) $u['_x'] = array_diff_key($u['_x'] ?? [], array_flip($gone));
        unset($u);
        file_put_contents($old = $this->written[] = storage_path('app/backups/older-' . Str::random(8) . '.json'), json_encode($db, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $old]));
        $this->assertStringContainsString('راجِع الحساب', Artisan::output());
        $this->assertSame([null, null, [$this->a->id]], array_map(fn (User $u) => hub_company_ids($u->fresh()), [$none, $all, $one]));
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $kept = $this->written[] = storage_path('app/backups/reach-' . Str::random(8) . '.json'));

        return $kept;
    }
}
