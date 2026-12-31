<?php

namespace Tests\Feature\Review23;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Security\Escalation;
use Database\Seeders\CoreSeeder;
use Tests\TestCase;

/** مراجعةٌ مستقلّة لفرع حراسة الحسابات: كلُّ اختبارٍ هنا عيبٌ قائم */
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
        $this->actingAs($this->owner)->from(route('m.create', 'hr'))->post(route('m.store', 'hr'), ['name' => 'موظفٌ عُبّئ ملفُّه',
            'email' => 'filled@test.local', 'status' => 'نشط', '_make_account' => 1, '_account_role' => $risky->id])->assertRedirectContains('stepup');
        $this->get(route('stepup.show', ['next' => route('m.create', 'hr', false)]))->assertOk();
        $page = $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->get(route('m.create', 'hr'))->assertOk()->getContent();
        $this->assertTrue(str_contains($page, 'موظفٌ عُبّئ ملفُّه'), 'عاد النموذجُ فارغاً بعد تأكيد الهويّة');
    }

    /** لا يربط حسابَه هو، فيفكّ ملفَّ زميله عن صاحبه ويفتح له حساباً ببريدٍ من عنده ويقرأ كلمتَه المؤقّتة */
    public function test_من_لا_يربط_نفسه_يفك_ملف_زميله_ويفتح_له_حسابا_ثانيا_فيقرأ_قسيمته(): void
    {
        $plain = Role::create(['name' => 'بسيط', 'scope' => 'all', 'flags' => [], 'matrix' => ['tasks' => ['v' => 1]]]);
        $hr = $this->person('hr', ['matrix' => ['hr' => ['v' => 1, 'e' => 1, 'staffAccounts' => 1], 'tasks' => ['v' => 1]]]);
        $boss = $this->person('boss', ['matrix' => ['payroll' => ['v' => 1]]]);
        $file = Employee::create(['name' => 'المحاسب', 'email' => $boss->email, 'status' => 'نشط']);
        $this->assertSame($boss->id, $file->fresh()->user_id);
        Attachment::create(['module' => 'hr', 'record_id' => $file->id, 'kind' => 'other', 'disk' => 'local', 'path' => 'hub/slip.pdf',
            'original_name' => 'قسيمة راتب المحاسب.pdf', 'mime' => 'application/pdf', 'size' => 15, 'av_status' => 'clean', 'uploaded_by' => $this->owner->id]);

        $this->stepped($hr)->post(route('staff.unlink', $file));
        $this->stepped($hr)->put(route('m.update', ['hr', $file]), ['name' => $file->name, 'email' => 'mine@test.local', 'status' => 'نشط']);
        $temp = $this->stepped($hr)->post(route('staff.account', $file), ['role_id' => $plain->id])->getSession()->get('temp_password');
        $puppet = User::where('email', 'mine@test.local')->first();
        if ($puppet === null) {                              // رُدّت خطوةٌ منها: لا حسابَ يقرأ به
            $this->assertNull($temp);

            return;
        }
        $puppet->forceFill(['password_changed_at' => now(), 'must_change_password' => false])->saveQuietly();   // بدّلها بالمؤقّتة التي قرأها

        $page = $this->actingAs($puppet->fresh())->get(route('portal.me'))->getContent();
        $this->assertFalse($temp !== null && str_contains($page, 'قسيمة راتب المحاسب'), 'قرأ قسيمةَ زميله بحسابٍ يعرف كلمتَه');
    }
}
