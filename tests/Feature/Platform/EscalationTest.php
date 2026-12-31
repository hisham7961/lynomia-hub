<?php

namespace Tests\Feature\Platform;

use App\Models\Candidate;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Support\Security\Escalation;
use Tests\TestCase;

/**
 * لا أحدَ يمنح سلطةً لا يملكها، ولا يغيّر سلطةَ حسابه — على كلّ بابٍ يكتب `users.role_id`.
 */
class EscalationTest extends TestCase
{
    private function role(string $name, array $flags = [], array $matrix = [], array $more = []): Role
    {
        return Role::create($more + ['name' => $name, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);
    }

    private function person(string $email, Role $role, array $more = []): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()] + $more);
    }

    /** إداريُّ مستخدمين يملك المهامّ وملفاتِ الموظفين — ولا يملك الرواتب ولا الأسرار */
    private function admin(array $more = []): User
    {
        return $this->person('admin@test.local', $this->role('إداري', ['users' => 1], [
            'tasks' => ['v' => 1, 'a' => 1, 'e' => 1], 'hr' => ['v' => 1, 'a' => 1, 'e' => 1],
            'recruit' => ['v' => 1, 'e' => 1],
        ], $more));
    }

    private function form(User $u, array $over = []): array
    {
        return $over + ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'status' => $u->status];
    }

    private function stepped(): self
    {
        return $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    /** ما يفوق المانحَ: رايةٌ، أو خانةُ مصفوفة، أو صلاحيةٌ دقيقة */
    private function beyond(): array
    {
        return [
            'راية الأسرار'  => $this->role('كاشف', ['secrets' => 1]),
            'راية الاعتماد' => $this->role('معتمد', ['approve' => 1]),
            'وحدة الرواتب'  => $this->role('رواتب', [], ['payroll' => ['v' => 1]]),
            'حذف المهام'    => $this->role('حاذف', [], ['tasks' => ['v' => 1, 'd' => 1]]),
            'حقل حسّاس'     => $this->role('رواتبُ الملفات', [], ['hr' => ['v' => 1, 'fieldsec' => 1]]),
        ];
    }

    // ── شاشةُ المستخدمين ──

    public function test_a_user_admin_cannot_create_an_account_above_their_own_rights(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $i = 0;
        foreach ($this->beyond() as $what => $role) {
            $mail = 'new' . (++$i) . '@test.local';
            $this->actingAs($admin)->stepped()->post('/admin/users', ['name' => 'جديد', 'email' => $mail,
                'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط'])->assertForbidden();
            $this->assertFalse(User::where('email', $mail)->exists(), "مُنح ما لا يملكه المانح: {$what}");
        }
    }

    public function test_a_user_admin_cannot_raise_someone_else(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $target = $this->person('t@test.local', $this->role('عاديّ', [], ['tasks' => ['v' => 1]]));
        foreach ($this->beyond() as $what => $role) {
            $this->actingAs($admin)->stepped()
                ->put("/admin/users/{$target->id}", $this->form($target, ['role_id' => $role->id]))->assertForbidden();
            $this->assertSame($target->role_id, $target->fresh()->role_id, "رُفع حسابُ غيره إلى: {$what}");
        }
    }

    public function test_nobody_changes_their_own_role_even_to_a_smaller_one(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $small = $this->role('أصغر', [], ['tasks' => ['v' => 1]]);

        $this->actingAs($admin)->put("/admin/users/{$admin->id}", $this->form($admin, ['role_id' => $small->id]))
            ->assertForbidden();
        $this->assertSame($admin->role_id, $admin->fresh()->role_id);

        // وحفظُ بياناته الأخرى يبقى له
        $this->actingAs($admin)->put("/admin/users/{$admin->id}", $this->form($admin, ['phone' => '55512345']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('55512345', $admin->fresh()->phone);
    }

    public function test_a_role_within_the_givers_rights_is_still_given(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $small = $this->role('منفّذ', [], ['tasks' => ['v' => 1, 'a' => 1]]);
        $target = $this->person('t@test.local', $this->role('مشاهد مهام', [], ['tasks' => ['v' => 1]]));

        $this->actingAs($admin)->put("/admin/users/{$target->id}", $this->form($target, ['role_id' => $small->id]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($small->id, $target->fresh()->role_id);
    }

    /** حسابٌ دورُه يفوق المحرِّر: يُحفظ هاتفُه وإيقافُه، ولا تُبدَّل كلمتُه ولا بريدُه */
    public function test_a_stronger_account_is_maintained_but_not_taken_over(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $strong = $this->person('strong@test.local', $this->role('كاشف', ['secrets' => 1]));
        $hash = $strong->password;

        $this->actingAs($admin)->put("/admin/users/{$strong->id}", $this->form($strong, ['phone' => '5551']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('5551', $strong->fresh()->phone);

        $this->actingAs($admin)->put("/admin/users/{$strong->id}",
            $this->form($strong, ['password' => 'Hacked!2026x']))->assertForbidden();
        $this->actingAs($admin)->put("/admin/users/{$strong->id}",
            $this->form($strong, ['email' => 'mine@test.local']))->assertForbidden();
        $this->assertSame($hash, $strong->fresh()->password);
        $this->assertSame('strong@test.local', $strong->fresh()->email);
    }

    /** والبابُ الجانبيّ نفسُه من ملفّات الموظفين: توحيدُ البريد يكتب هويّةَ الدخول */
    public function test_aligning_a_staff_file_does_not_take_over_a_stronger_account(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $strong = $this->person('strong@test.local', $this->role('كاشف', ['secrets' => 1]));
        $emp = Employee::create(['name' => 'قويّ', 'email' => 'strong@test.local', 'status' => 'نشط']);
        $emp->forceFill(['user_id' => $strong->id, 'email' => 'mine@test.local'])->saveQuietly();

        // الاسمُ يُوحَّد، والبريدُ يبقى ويُقال لماذا: لا تُردّ العمليةُ كلُّها
        $this->actingAs($admin)->post("/staff/{$emp->id}/align")->assertRedirect()
            ->assertSessionHas('ok', fn ($said) => str_contains((string) $said, 'بقي بريدُ الحساب كما هو') && str_contains((string) $said, 'مالكُ النظام'));
        $this->assertSame(['قويّ', 'strong@test.local'], [$strong->fresh()->name, $strong->fresh()->email]);
    }

    public function test_the_list_offers_only_what_the_server_accepts(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $over = $this->beyond();
        $small = $this->role('دورٌ-مسموحٌ-به', [], ['tasks' => ['v' => 1]]);

        $ids = Escalation::assignable($admin)->pluck('id')->all();
        $this->assertContains($small->id, $ids);
        foreach ($over as $r) $this->assertNotContains($r->id, $ids);
        $this->assertSame(Role::count(), Escalation::assignable($this->owner)->count(), 'المالكُ يمنح كلَّ دور');

        $this->actingAs($admin)->get('/admin/users/create')->assertOk()
            ->assertSee('دورٌ-مسموحٌ-به')->assertDontSee('رواتبُ الملفات');
        Employee::create(['name' => 'بلا حساب', 'email' => 'noacc@test.local', 'status' => 'نشط']);
        $this->actingAs($admin)->get('/staff')->assertOk()
            ->assertSee('دورٌ-مسموحٌ-به')->assertDontSee('رواتبُ الملفات');

        // والدورُ الحاليّ لحسابٍ أقوى يبقى مختاراً في نموذجه — وإلا بدّله الحفظُ صامتاً
        $strong = $this->person('strong@test.local', $over['راية الأسرار']);
        $this->actingAs($admin)->get("/admin/users/{$strong->id}/edit")->assertOk()
            ->assertSee('value="' . $strong->role_id . '" selected', false);
    }

    // ── نطاقُ المشاريع والحقولُ المحجوبة ──

    public function test_a_project_scoped_giver_cannot_hand_out_all_projects(): void
    {
        $this->seedCore();
        $admin = $this->admin(['scope' => 'proj']);
        $this->assertNotNull(Escalation::beyondRole($admin, $this->role('الكل', [], ['tasks' => ['v' => 1]])));
        $this->assertNull(Escalation::beyondRole($admin,
            $this->role('مشاريعه', [], ['tasks' => ['v' => 1]], ['scope' => 'proj'])));
    }

    public function test_a_field_hidden_from_the_giver_cannot_be_opened_for_others(): void
    {
        $this->seedCore();
        $admin = $this->admin(['field_rules' => ['tasks' => ['due' => 'hide']]]);
        $this->assertNotNull(Escalation::beyondRole($admin, $this->role('يراه', [], ['tasks' => ['v' => 1]])));
        $this->assertNull(Escalation::beyondRole($admin,
            $this->role('لا يراه', [], ['tasks' => ['v' => 1]], ['field_rules' => ['tasks' => ['due' => 'hide']]])));
    }

    // ── فتحُ الحساب من ملفّ الموظف، ونموذجِه، والتعيين ──

    public function test_the_staff_the_form_and_the_hire_doors_refuse_the_same(): void
    {
        $this->seedCore();
        $admin = $this->admin();
        $role = $this->role('كاشف', ['secrets' => 1]);
        $emp = Employee::create(['name' => 'أ', 'email' => 'a@test.local', 'status' => 'نشط']);
        $c = Candidate::create(['name' => 'ب', 'job' => 'مطوّر', 'email' => 'b@test.local', 'stage' => 'مقابلة']);

        $this->actingAs($admin)->stepped()->post("/staff/{$emp->id}/account", ['role_id' => $role->id])->assertForbidden();
        $this->actingAs($admin)->stepped()->post("/candidates/{$c->id}/hire", ['role_id' => $role->id])->assertForbidden();
        $this->actingAs($admin)->stepped()->post('/m/hr', ['name' => 'ج', 'email' => 'c@test.local',
            'status' => 'نشط', '_make_account' => '1', '_account_role' => $role->id])->assertForbidden();

        $this->assertSame(0, User::whereIn('email', ['a@test.local', 'b@test.local', 'c@test.local'])->count());
        $this->assertFalse(Employee::where('email', 'c@test.local')->exists(), 'رُفض الطلبُ بعد أن حُفظ نصفُه');
    }

    // ── تأكيدُ الهويّة ──

    public function test_giving_a_sensitive_role_asks_for_identity_first(): void
    {
        $this->seedCore();
        $role = $this->role('كاشف', ['secrets' => 1]);
        $u = $this->person('t@test.local', $this->role('عاديّ', [], ['tasks' => ['v' => 1]]));
        $emp = Employee::create(['name' => 'أ', 'email' => 'a@test.local', 'status' => 'نشط']);
        $new = ['name' => 'ن', 'email' => 'n@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط'];

        $this->assertStringContainsString('/stepup',
            (string) $this->actingAs($this->owner)->post('/admin/users', $new)->headers->get('Location'));
        $this->put("/admin/users/{$u->id}", $this->form($u, ['role_id' => $role->id]));
        $this->post("/staff/{$emp->id}/account", ['role_id' => $role->id]);
        $this->post('/m/hr', ['name' => 'ج', 'email' => 'c@test.local', 'status' => 'نشط',
            '_make_account' => '1', '_account_role' => $role->id]);
        $this->assertSame(0, User::where('role_id', $role->id)->count(), 'مُنح دورٌ حسّاس بلا تأكيد هويّة');
        $this->assertFalse(Employee::where('email', 'c@test.local')->exists());

        // ودورٌ عاديّ بلا احتكاك
        $this->put("/admin/users/{$u->id}", $this->form($u, ['role_id' => $this->employee->role_id]))->assertRedirect('/admin/users');
        $this->assertSame($this->employee->role_id, $u->fresh()->role_id);

        $this->stepped()->post('/admin/users', $new)->assertSessionHasNoErrors();
        $this->assertSame(1, User::where('role_id', $role->id)->count());
    }

    // ── الأبوابُ التي لا تعرف وحدةَ المستخدمين أصلاً ──

    public function test_the_generic_engine_and_import_never_write_users(): void
    {
        $this->seedCore();
        $body = ['name' => 'x', 'email' => 'x@test.local', 'roleId' => $this->owner->role_id, 'role_id' => $this->owner->role_id];
        $this->actingAs($this->owner);
        $this->post('/m/users', $body)->assertNotFound();
        $this->put('/m/users/' . $this->employee->id, $body)->assertNotFound();
        $this->post('/m/users/' . $this->employee->id . '/status', ['status' => 'موقوف'])->assertNotFound();
        $this->assertNotSame($this->owner->role_id, $this->employee->fresh()->role_id);
    }
}
