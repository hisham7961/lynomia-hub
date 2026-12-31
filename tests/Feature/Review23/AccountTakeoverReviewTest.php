<?php

namespace Tests\Feature\Review23;

use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\VaultSecret;
use App\Support\Security\Escalation;
use Database\Seeders\CoreSeeder;
use Tests\TestCase;

/** مراجعةٌ مستقلّة لحراسة الحسابات: كلُّ اختبارٍ هنا عيبٌ وُجد ثم أُصلح */
class AccountTakeoverReviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        if (! Role::where('name', 'عضو فريق')->exists()) $this->seed(CoreSeeder::class);
    }

    private function person(string $name, array $role, array $more = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . $name, 'scope' => 'all', 'flags' => [], 'matrix' => []]);

        return $this->withRole($name, $r, $more);
    }

    private function withRole(string $name, Role $r, array $more = []): User
    {
        return User::create($more + ['name' => 'شخص ' . $name, 'email' => $name . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function seeded(string $role): Role
    {
        return Role::where('name', $role)->orderBy('id')->firstOrFail();
    }

    private function stepped(User $by): self
    {
        return $this->actingAs($by->fresh())->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    private function reset(User $by, User $u): int
    {
        $u = $u->fresh();

        return $this->stepped($by)->put(route('users.update', $u), ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id,
            'status' => $u->status, 'companies' => (array) $u->companies, 'password' => 'Taken!2026xyz'])->status();
    }

    /** هجرةُ 2026_09_28 أعطت `hr:fieldsec` لكلّ دورٍ يرى الموظفين، ومنها «عضو فريق» على كلّ نظامٍ سبقها */
    public function test_كلمة_عضو_الفريق_لا_تعاد_على_نظام_رقّي_وهو_لا_يقرأ_راتب_أحد(): void
    {
        (require database_path('migrations/2026_09_28_000001_grant_fieldsec_to_existing_roles.php'))->up();
        $admin = $this->person('admin', ['flags' => ['users' => 1], 'matrix' => ['tasks' => ['v' => 1]]]);
        $member = $this->withRole('member', $this->seeded('عضو فريق'));
        Employee::create(['name' => 'زميل', 'email' => 'x@test.local', 'status' => 'نشط', 'salary' => 900]);
        $this->assertTrue(hub_can($member, 'hr', 'fieldsec'));
        $this->assertFalse(hub_scope(Employee::query(), 'hr', $member)->exists(), 'العضو يقرأ ملفّاً فالمثالُ لا يصلح');

        $this->assertSame(302, $this->reset($admin, $member), 'مُنعت كلمةُ عضوٍ لا يقرأ ملفّاً واحداً');
    }

    public function test_مدير_بالدور_المبذور_ومعه_راية_المستخدمين_لا_يفتح_حساب_عضو_فريق(): void
    {
        $r = $this->seeded('مدير');
        $r->update(['flags' => ['users' => 1] + (array) $r->flags]);
        $manager = $this->withRole('manager', $r);

        $this->stepped($manager)->post(route('users.store'), ['name' => 'موظف جديد', 'email' => 'new@test.local', 'status' => 'نشط',
            'role_id' => $this->seeded('عضو فريق')->id, 'password' => 'Fresh!2026xyz']);
        $this->assertTrue(User::where('email', 'new@test.local')->exists(),
            'ردّه الحارس: ' . Escalation::beyondRole($manager->fresh(), $this->seeded('عضو فريق')));
    }

    public function test_مدير_موارد_يملك_كل_شيء_عدا_الخزنة_ومعه_مفتاح_فتح_الحسابات_لا_يفتح_حساب_عضو_فريق(): void
    {
        $matrix = [];
        foreach (array_keys(config('hub.modules')) as $m) $matrix[$m] = ['v' => 1, 'a' => 1, 'e' => 1];
        $matrix['hr']['staffAccounts'] = 1;
        $matrix['vault'] = [];                                                     // قالبُ الموارد بلا خزنة
        $hr = $this->person('hr', ['flags' => ['approve' => 1, 'exp' => 1], 'matrix' => $matrix]);
        $emp = Employee::create(['name' => 'موظف جديد', 'email' => 'new@test.local', 'status' => 'نشط']);

        $this->stepped($hr)->post(route('staff.account', $emp), ['role_id' => $this->seeded('عضو فريق')->id]);
        $this->assertNotNull($emp->fresh()->user_id,
            'ردّه الحارس: ' . Escalation::beyondRole($hr->fresh(), $this->seeded('عضو فريق')));
    }

    public function test_يخرج_العضو_من_المشروع_ثم_تؤخذ_كلمته_ثم_يعاد_فيقرأ_الآخذ_الرواتب(): void
    {
        $admin = $this->person('admin', ['flags' => ['users' => 1], 'matrix' => ['projects' => ['v' => 1, 'e' => 1, 'projTeam' => 1]]]);
        $member = $this->withRole('member', $this->seeded('عضو فريق'));
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ', 'members' => [$member->id]]);
        PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-11', 'status' => 'مسودة', 'project_id' => $p->id]);
        $this->assertSame(403, $this->reset($admin, $member));

        $set = function (array $members) use ($admin, $p) {
            $p = $p->fresh();
            $this->stepped($admin)->put(route('m.update', ['projects', $p->id]),
                ['name' => $p->name, 'status' => $p->status, 'members' => $members])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($members, array_values((array) $p->fresh()->members), 'لم تُحفظ العضويّة فالمثالُ لا يصلح');
        };
        $set([$this->owner->id]);
        $this->travel(6)->minutes();                       // قائمةُ مشاريعه محفوظةٌ خمسَ دقائق
        $code = $this->reset($admin, $member);
        $set([$member->id]);
        $this->travel(6)->minutes();
        $this->assertTrue(hub_scope(PayrollRun::query(), 'payroll', $member->fresh())->exists());

        $this->assertSame(403, $code, 'أُضعف الحسابُ من بابِ المشروع ثم أُخذ وعاد يقرأ الرواتب');
    }

    /** `holds` نفسُها تعدّ أمرَ الأجهزة أثراً لراية المراقبة، ولا يُسأل عن أيٍّ منهما عند أخذ الحساب */
    public function test_حساب_يأمر_الأجهزة_أو_يقرأ_الوثائق_السرية_يؤخذ_ممن_لا_يملكهما(): void
    {
        $admin = $this->person('admin', ['flags' => ['users' => 1], 'matrix' => ['files' => ['v' => 1], 'endpoints' => ['v' => 1]]]);
        $got = [];
        foreach (['يأمر الأجهزة' => ['matrix' => ['endpoints' => ['v' => 1, 'command' => 1]]],
            'يقرأ السري' => ['matrix' => ['files' => ['v' => 1, 'docsec' => 1]]],
            'مراقبٌ وأمن' => ['flags' => ['monitor' => 1]]] as $what => $role) {
            if ($this->reset($admin, $this->person('t' . count($got) . strlen($what), $role)) !== 403) $got[] = $what;
        }

        $this->assertSame([], $got, 'حساباتٌ أُخذت وفيها ما لا يملكه الآخذ');
    }

    public function test_محصور_بعملاء_يفتح_حسابا_بكلمة_يعرفها_يرى_كل_العملاء(): void
    {
        $mine = Client::create(['name' => 'عميلي']);
        $other = Client::create(['name' => 'عميل غيري']);
        $role = ['flags' => ['users' => 1], 'matrix' => ['clients' => ['v' => 1], 'hr' => ['v' => 1, 'e' => 1]]];
        $admin = $this->person('admin', $role);
        ClientMembership::create(['client_id' => $mine->id, 'user_id' => $admin->id, 'role' => 'viewer', 'status' => 'active']);
        $this->assertSame([$mine->id], hub_client_ids($admin));
        $give = Role::create(['name' => 'قارئ عملاء', 'scope' => 'all', 'flags' => [], 'matrix' => ['clients' => ['v' => 1]]]);

        $this->stepped($admin)->post(route('users.store'), ['name' => 'دمية', 'email' => 'puppet@test.local', 'status' => 'نشط',
            'role_id' => $give->id, 'password' => 'Fresh!2026xyz']);
        $puppet = User::where('email', 'puppet@test.local')->first();
        if ($puppet === null) {                              // رُدّ الفتح: الحصرُ محفوظ
            $this->assertNull($puppet);

            return;
        }
        $this->assertFalse(hub_scope(Client::query(), 'clients', $puppet)->whereKey($other->id)->exists(),
            'الحسابُ الجديد لم يرث حصرَ فاتحه بالعملاء');
    }

    public function test_تأكيد_الهوية_يمحو_نموذج_الموظف_كله_بعد_تعبئته(): void
    {
        $risky = Role::create(['name' => 'مصدّر', 'scope' => 'all', 'flags' => ['exp' => 1], 'matrix' => ['tasks' => ['v' => 1]]]);
        $ask = $this->actingAs($this->owner)->from(route('m.create', 'hr'))->post(route('m.store', 'hr'), ['name' => 'موظفٌ عُبّئ ملفُّه',
            'email' => 'filled@test.local', 'status' => 'نشط', '_make_account' => 1, '_account_role' => $risky->id])->assertRedirectContains('stepup')->headers->get('Location');
        $this->get($ask)->assertOk();
        // أكّد بمفتاح مروره: صفحةُ التأكيد نفسُها تعيده
        $page = $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->followingRedirects()->get($ask)->assertOk()->getContent();
        $this->assertTrue(str_contains($page, 'موظفٌ عُبّئ ملفُّه'), 'عاد النموذجُ فارغاً بعد تأكيد الهويّة');
    }

    /** كان يفكّ ملفَّ زميله عن صاحبه ويفتح له حساباً ببريدٍ من عنده ويقرأ كلمتَه المؤقّتة، فيقرأ بوّابتَه */
    public function test_ملفُّ_حسابٍ_أقوى_لا_يُفكّ_عنه_ليُفتح_له_حسابٌ_ثانٍ(): void
    {
        $plain = Role::create(['name' => 'بسيط', 'scope' => 'all', 'flags' => [], 'matrix' => ['tasks' => ['v' => 1]]]);
        $hr = $this->person('hr', ['matrix' => ['hr' => ['v' => 1, 'e' => 1, 'staffAccounts' => 1], 'tasks' => ['v' => 1]]]);
        $boss = $this->person('boss', ['matrix' => ['payroll' => ['v' => 1]]]);
        $file = Employee::create(['name' => 'المحاسب', 'email' => $boss->email, 'status' => 'نشط']);
        $this->assertSame($boss->id, $file->fresh()->user_id);

        $this->stepped($hr)->post(route('staff.unlink', $file))->assertForbidden();
        $this->assertSame($boss->id, $file->fresh()->user_id);
        $this->stepped($this->owner)->post(route('staff.unlink', $file))->assertRedirect();   // ومالكُ النظام يفكّه
        $this->assertNull($file->fresh()->user_id);
    }

    /** من يضع الناسَ في المشاريع يصنع ما يقرؤه الحساب: «لا يقرأ شيئاً اليوم» لا تكفيه وفي الوحدة سجلٌّ في مشروع */
    public function test_دورُ_المشاريع_يُمنح_لمن_لا_يصنع_به_ما_لا_يراه(): void
    {
        $member = Role::create(['name' => 'قارئ الرواتب بمشاريعه', 'scope' => 'proj', 'flags' => [], 'matrix' => ['payroll' => ['v' => 1]]]);
        $wide = Role::create(['name' => 'قارئ الرواتب كلها', 'scope' => 'all', 'flags' => [], 'matrix' => ['payroll' => ['v' => 1]]]);
        $plain = $this->person('plain', ['flags' => ['users' => 1]]);
        $mover = $this->person('mover', ['flags' => ['users' => 1], 'matrix' => ['projects' => ['v' => 1, 'e' => 1]]]);
        PayrollRun::create(['name' => 'مسيّرُ الشركة', 'month' => '2026-10', 'status' => 'مسودة']);
        foreach ([$plain, $mover] as $by) {
            $this->assertNull(Escalation::beyondRole($by, $member));
            $this->assertStringContainsString('عرض', (string) Escalation::beyondRole($by, $wide));
        }

        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        PayrollRun::create(['name' => 'مسيّرُ المشروع', 'month' => '2026-11', 'status' => 'مسودة', 'project_id' => $p->id]);
        $this->assertNull(Escalation::beyondRole($plain, $member));
        $this->assertStringContainsString('عرض', (string) Escalation::beyondRole($mover, $member));

        // وحسابٌ قائمٌ في المشروع يقرأ بالدور الجديد ما فيه
        $sits = $this->withRole('sits', Role::create(['name' => 'بلا شيء', 'scope' => 'proj', 'flags' => [], 'matrix' => []]));
        $p->update(['members' => [$sits->id]]);
        cache()->flush();
        $this->assertStringContainsString('عرض', (string) Escalation::beyondRole($plain, $member, $sits->fresh()));
        $this->assertNotContains($member->id, Escalation::assignable($plain, $sits->fresh())->pluck('id')->all());
    }

    /** اسمُ الخزنة في مشروعٍ لا يُعدّ على من يضيف إليه، وما يقرؤه صاحبُ الحساب الآن يُعدّ */
    public function test_خزنةُ_المشروع_تُعدّ_على_من_يقرؤها_الآن(): void
    {
        $mover = $this->person('mover', ['flags' => ['users' => 1], 'matrix' => ['projects' => ['v' => 1, 'e' => 1]]]);
        $member = $this->person('member', ['scope' => 'proj', 'matrix' => ['vault' => ['v' => 1]]]);
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        VaultSecret::create(['title' => 'خادم', 'project_id' => $p->id]);
        $this->assertSame(302, $this->reset($mover, $member));
        $p->update(['members' => [$member->id]]);
        cache()->flush();
        $this->assertSame(403, $this->reset($mover, $member));
    }

    public function test_النموذج_يبقى_مكتوباً_بعد_كلمةٍ_خاطئة_ثم_صحيحة_ولا_تُحفظ_كلمةُ_الحساب(): void
    {
        $risky = Role::create(['name' => 'مصدّر', 'scope' => 'all', 'flags' => ['exp' => 1], 'matrix' => ['tasks' => ['v' => 1]]]);
        $this->owner->forceFill(['password' => 'Owner!2026xyz'])->saveQuietly();
        $next = route('users.create', [], false);
        $ask = $this->actingAs($this->owner->fresh())->post(route('users.store'), ['name' => 'مكتوبٌ من قبل', 'email' => 'typed@test.local', 'status' => 'نشط',
            'role_id' => $risky->id, 'password' => 'Fresh!2026xyz'])->assertRedirectContains('stepup')->headers->get('Location');
        $this->assertStringNotContainsString('Fresh!2026xyz', json_encode(session()->all()));
        parse_str((string) parse_url((string) $ask, PHP_URL_QUERY), $q);
        $this->get($ask)->assertOk();
        $this->getJson(route('dashboard'));                                  // نبضةٌ من صفحة التأكيد تمحو ما يعيش طلباً واحداً
        $this->from($ask)->post(route('stepup.verify'), ['answer' => 'خطأ', 'next' => $next, 'typed' => $q['typed']])->assertRedirect($ask);
        $this->get($ask)->assertOk();
        $this->post(route('stepup.verify'), ['answer' => 'Owner!2026xyz', 'next' => $next, 'typed' => $q['typed']])->assertRedirect($next);
        $this->get($next)->assertOk()->assertSee('مكتوبٌ من قبل')->assertSee('typed@test.local')->assertDontSee('Fresh!2026xyz');
        $this->get($next)->assertOk()->assertDontSee('مكتوبٌ من قبل');       // مرّةً واحدة
    }

    /** دورُ المشاريع يكشف حقلاً لا يراه المانح: يُمنح إن كان لا يقرأ به سجلاً، ولا يُمنح إن كان يكتبه */
    public function test_الحقلُ_المحجوبُ_عن_المانح_لا_يُفتح_بدورٍ_يكتبه(): void
    {
        $hr = $this->person('hr', ['matrix' => ['hr' => ['v' => 1, 'a' => 1, 'e' => 1, 'staffAccounts' => 1]]]);
        $role = fn (string $name, array $ops) => Role::create(['name' => $name, 'scope' => 'proj', 'flags' => [], 'matrix' => ['hr' => $ops]]);
        $this->assertSame('hide', hub_field_mode($hr, 'hr', 'salary'));
        $this->assertNull(Escalation::beyondRole($hr, $role('يرى', ['v' => 1, 'fieldsec' => 1])));
        $this->assertStringContainsString('حقل', (string) Escalation::beyondRole($hr, $role('يكتب', ['v' => 1, 'a' => 1, 'fieldsec' => 1])));
    }

    public function test_حسابُ_الموظف_يرث_حصرَ_فاتحه_بالعملاء(): void
    {
        $mine = Client::create(['name' => 'عميلي']);
        $hr = $this->person('hr', ['matrix' => ['clients' => ['v' => 1], 'hr' => ['v' => 1, 'e' => 1, 'staffAccounts' => 1]]]);
        ClientMembership::create(['client_id' => $mine->id, 'user_id' => $hr->id, 'role' => 'viewer', 'status' => 'active']);
        $give = Role::create(['name' => 'قارئ عملاء', 'scope' => 'all', 'flags' => [], 'matrix' => ['clients' => ['v' => 1]]]);
        $emp = Employee::create(['name' => 'جديد', 'email' => 'fresh@test.local', 'status' => 'نشط']);
        $this->stepped($hr)->post(route('staff.account', $emp), ['role_id' => $give->id])->assertSessionHasNoErrors();
        $this->assertSame([$mine->id], hub_client_ids($emp->fresh()->user));
    }
}
