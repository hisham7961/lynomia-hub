<?php

namespace Tests\Feature\Platform;

use App\Models\Attachment;
use App\Models\Candidate;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Company;
use App\Models\Employee;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\VaultSecret;
use Database\Seeders\CoreSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * **حسابٌ أقوى منك لا تأخذه.**
 *
 * من يضع كلمةَ مرور حسابٍ أو بريدَه، أو يطفئ خطوتيه، أو يفكّ قفله، يدخل به إن شاء. فحاملُ راية المستخدمين
 * الذي لا يرى الرواتبَ كان يضع كلمةً لحساب المحاسب ثم يدخل ويراها. القاعدةُ هنا على كلّ بابٍ يكتب هذه
 * الأعمدة: لا تُمسّ لحسابٍ فيه ما لا يملكه الفاعل من رايةٍ أو خانةٍ حسّاسة أو شركة.
 */
class AccountTakeoverTest extends TestCase
{
    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة ألف', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة باء', 'status' => 'نشطة']);
    }

    /** @param list<Company> $companies */
    private function person(string $name, array $matrix = [], array $companies = [], array $flags = [], array $more = []): User
    {
        $role = Role::create(($more['role'] ?? []) + ['name' => 'دور ' . $name, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);
        unset($more['role']);

        return User::create($more + ['name' => 'شخص ' . $name, 'email' => $name . '@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => array_map(fn (Company $c) => $c->id, $companies)]);
    }

    /** إداريُّ مستخدمين: الرايةُ والمهامّ وملفاتُ الموظفين بلا حقولها الحسّاسة، ولا شيء غيرها */
    private function admin(array $companies = [], array $matrix = []): User
    {
        return $this->person('admin' . User::count(), $matrix + ['tasks' => ['v' => 1, 'a' => 1, 'e' => 1],
            'hr' => ['v' => 1, 'a' => 1, 'e' => 1], 'recruit' => ['v' => 1, 'e' => 1]], $companies, ['users' => 1]);
    }

    private function stepped(User $by): self
    {
        return $this->actingAs($by->fresh())->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    /** حفظُ نموذج الحساب كما يرسله المتصفّح، وفوقه ما يبدّله الفاعل */
    private function save(User $by, User $u, array $with = []): TestResponse
    {
        $u = $u->fresh();

        return $this->stepped($by)->put(route('users.update', $u), $with + ['name' => $u->name, 'email' => $u->email,
            'role_id' => $u->role_id, 'status' => $u->status, 'companies' => (array) $u->companies,
            'expires_at' => $u->expires_at ? substr((string) $u->expires_at, 0, 10) : null, 'allowed_ips' => $u->allowed_ips]);
    }

    private function lock(User $u): User
    {
        $u->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => 'JBSWY3DPEHPK3PXP',
            'locked_until' => now()->addHours(3), 'failed_attempts' => 5])->saveQuietly();

        return $u->fresh();
    }

    /** الأبوابُ الأربعة التي تعطي حسابَ غيرك، وهل فُتح كلٌّ منها */
    private function opened(User $by, User $u): array
    {
        $was = $this->lock($u);
        $status = [
            'كلمة المرور' => $this->save($by, $u, ['password' => 'Taken!2026xyz'])->status(),
            'البريد' => $this->save($by, $u, ['email' => 'mine' . User::count() . '-' . $u->email])->status(),
            'إطفاء الخطوتين' => $this->stepped($by)->post(route('users.twofa.off', $u))->status(),
            'فكّ القفل' => $this->stepped($by)->post(route('users.unlock', $u))->status(),
        ];
        $now = $u->fresh();
        $changed = [
            'كلمة المرور' => $now->password !== $was->password,
            'البريد' => $now->email !== $was->email,
            'إطفاء الخطوتين' => ! $now->totp_enabled,
            'فكّ القفل' => $now->locked_until === null,
        ];
        foreach ($status as $door => $code) {
            $this->assertSame($changed[$door] ? 302 : 403, $code, "بابٌ لا يقول ما فعل: {$door} على {$u->name}");
        }

        return array_keys(array_filter($changed));
    }

    // ── ١ · الخانات الحسّاسة ──

    public function test_an_account_that_holds_a_sensitive_cell_is_not_taken_over(): void
    {
        $admin = $this->admin();
        $cells = [
            'payroll-reader' => [['payroll' => ['v' => 1]], 'مسيّرات الرواتب'],
            'salary-reader' => [['hr' => ['v' => 1, 'fieldsec' => 1]], 'ملفات الموظفين'],
            'vault-reader' => [['vault' => ['v' => 1]], 'الخزنة'],
            'finance-writer' => [['fin' => ['v' => 1, 'e' => 1]], 'المحاسبة'],
            'ledger-writer' => [['entries' => ['v' => 1, 'a' => 1]], 'قيود اليومية'],
            'bank-writer' => [['banks' => ['v' => 1, 'a' => 1]], 'البنوك'],
            'bank-poster' => [['banks' => ['v' => 1, 'bankPost' => 1]], 'البنوك'],
            'purchase-approver' => [['purchases' => ['v' => 1, 'approve' => 1]], 'المشتريات'],
        ];
        foreach ($cells as $name => [$matrix, $where]) {
            $strong = $this->person($name, $matrix);
            $this->assertSame([], $this->opened($admin, $strong), "أُخذ حسابُ {$name}");
            $page = $this->save($admin, $strong, ['password' => 'Taken!2026xyz'])->getContent();
            $this->assertStringContainsString($where, $page, 'الرفضُ لا يسمّي ما ينقص');
            $this->assertStringContainsString('مالكُ النظام', $page, 'الرفضُ لا يقول المخرج');
        }
    }

    /** وما زِيد له في شركةٍ بعينها كما في دوره: من لا يملكه هناك لا يأخذ الحسابَ به */
    public function test_an_account_with_an_act_in_one_company_is_not_taken_over(): void
    {
        $admin = $this->admin();
        $give = fn (User $u, Company $c) => \App\Models\UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $c->id, 'module' => 'fin', 'ops' => ['e'],
            'starts_at' => now(), 'reason' => 'محاسب الشركة الأولى', 'granted_by' => $this->owner->id]);
        $kid = function (string $name, bool $given) use ($give): User {
            $u = $this->person($name, ['fin' => ['v' => 1]], [$this->a, $this->b]);
            if ($given) $give($u, $this->a);

            return $u;
        };
        $this->assertCount(4, $this->opened($admin, $kid('plain-reader', false)));
        $this->assertSame([], $this->opened($admin, $one = $kid('company-writer', true)));

        // ومن يملكه في شركةٍ أخرى لا يكفيه، ومن يملكه فيها يكفيه
        $peer = $this->person('peer', ['fin' => ['v' => 1]], [$this->a, $this->b], ['users' => 1]);
        $give($peer, $this->b);
        $this->assertSame([], $this->opened($peer, $one));
        $give($peer, $this->a);
        $this->assertCount(4, $this->opened($peer, $kid('second-writer', true)));
    }

    /** ملفٌّ مربوطٌ بحسابٍ واسمُه وبريدُه غيرُ ما في الحساب */
    private function drifted(string $name, array $matrix = ['tasks' => ['v' => 1]], bool $named = true): Employee
    {
        $u = $this->person($name, $matrix);
        $emp = Employee::create(['name' => ($named ? 'ملفّ ' : 'شخص ') . $name, 'email' => $u->email, 'status' => 'نشط']);
        $emp->forceFill(['user_id' => $u->id, 'email' => 'new-' . $u->email])->saveQuietly();

        return $emp;
    }

    /**
     * توحيدُ الحساب على ملفّه: الاسمُ لمن يحرّر الملفّ، والبريدُ هويّةُ الدخول — من بدّله إلى بريدٍ يقرؤه فتح به
     * «نسيت كلمة المرور». فلا ينقله إلا من يفتح الحسابات، ولا إلى حسابٍ فيه ما لا يملكه.
     */
    public function test_the_employee_file_moves_the_email_only_for_those_who_open_accounts(): void
    {
        $hr = $this->person('hr', ['hr' => ['v' => 1, 'a' => 1, 'e' => 1]]);
        $opener = $this->person('opener', ['hr' => ['v' => 1, 'e' => 1, 'staffAccounts' => 1]]);
        $align = function (User $by, Employee $emp): array {
            $said = (string) $this->stepped($by)->post(route('staff.align', $emp))->assertRedirect()->getSession()->get('ok');
            $u = $emp->user->fresh();

            return [$u->name === $emp->name, $u->email === $emp->email, $said];
        };

        // `hr:e` وحدَها: الاسمُ كما كان، والبريدُ يبقى ويُقال من يبدّله — لا رفضَ للعملية كلِّها
        [$named, $mailed, $said] = $align($hr, $this->drifted('one'));
        $this->assertSame([true, false], [$named, $mailed]);
        $this->assertStringContainsString('إدارةُ المستخدمين', $said);

        // ومن يفتح الحسابات ينقلهما: مالكٌ، أو رايةُ المستخدمين، أو مفتاحُ `hr:staffAccounts`
        foreach (['owner' => $this->owner, 'admin' => $this->admin(), 'opener' => $opener] as $who => $by) {
            [$named, $mailed] = $align($by, $this->drifted('by-' . $who));
            $this->assertSame([true, true], [$named, $mailed], "لم يُوحَّد بيد {$who}");
        }

        // إلا على حسابٍ أقوى: يبقى بريدُه ويُسمّى ما ينقص
        foreach (['opener' => $opener, 'admin' => $this->admin()] as $who => $by) {
            [$named, $mailed, $said] = $align($by, $this->drifted('payer-' . $who, ['payroll' => ['v' => 1]]));
            $this->assertSame([true, false], [$named, $mailed], "نُقل بريدُ حسابٍ يقرأ الرواتب بيد {$who}");
            $this->assertStringContainsString('مسيّرات الرواتب', $said);
        }

        // والشاشةُ: لا زرَّ لمن لا يغيّر به شيئاً، ومعه السبب
        [$mail, $both] = [$this->drifted('mail-only', named: false), $this->drifted('both')];
        $this->stepped($hr)->get(route('staff.index'))->assertOk()->assertSee(route('staff.align', $both), false)
            ->assertDontSee(route('staff.align', $mail), false)->assertSee('إدارةُ المستخدمين');
        $this->stepped($opener)->get(route('staff.index'))->assertOk()->assertSee(route('staff.align', $mail), false);
    }

    /** إعادةُ كلمة موظفٍ عاديّ تبقى عملَ إدارة المستخدمين، ولو كان في دوره ما ليس في دور المدير */
    public function test_an_ordinary_account_is_still_managed_by_the_user_admin(): void
    {
        $admin = $this->admin();
        $ordinary = $this->person('ordinary', ['tasks' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1], 'clients' => ['v' => 1, 'e' => 1],
            'projects' => ['v' => 1, 'e' => 1, 'fieldsec' => 1], 'stock' => ['v' => 1, 'e' => 1], 'fin' => ['v' => 1],
            'banks' => ['v' => 1], 'hr' => ['v' => 1]]);
        $this->assertCount(4, $this->opened($admin, $ordinary));

        // ومن يملك الخانةَ نفسَها يدير حسابَ صاحبها، والمالكُ يدير الجميع
        $payer = $this->person('payer', ['payroll' => ['v' => 1]]);
        $this->assertCount(4, $this->opened($this->admin([], ['payroll' => ['v' => 1]]), $payer));
        $this->assertCount(4, $this->opened($this->owner, $this->person('vault-holder', ['vault' => ['v' => 1]])));
    }

    // ── ٢ · الطريقُ بخطوتين ──

    /** يُنزَل الدورُ ثم توضع الكلمةُ ثم يعيد المالكُ الدور: فالدورُ والشركاتُ والحدودُ محروسةٌ بالحارس نفسه */
    public function test_a_stronger_account_cannot_be_weakened_first_and_taken_after(): void
    {
        $admin = $this->admin();
        $strong = $this->person('payer', ['payroll' => ['v' => 1]], [$this->a], [], ['allowed_ips' => '10.0.0.0/8', 'expires_at' => '2027-06-30']);
        $plain = $this->person('plain', ['tasks' => ['v' => 1]])->role;

        foreach (['role_id' => $plain->id, 'allowed_ips' => '', 'expires_at' => '2030-01-01', 'companies' => [$this->a->id, $this->b->id]] as $k => $v) {
            $before = $strong->fresh()->getRawOriginal($k);
            $this->save($admin, $strong, [$k => $v])->assertForbidden();
            $this->assertSame($before, $strong->fresh()->getRawOriginal($k), "بُدّل {$k} لحسابٍ أقوى");
        }

        // وما لا يعطي الفاعلَ شيئاً يبقى له: الهاتفُ والإيقافُ والحذفُ، وهو ما يُفعل حين يُسرق حساب
        $this->save($admin, $strong, ['phone' => '55512345', 'status' => User::STATUS_SUSPENDED])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['55512345', User::STATUS_SUSPENDED], [$strong->fresh()->phone, $strong->fresh()->status]);
        $this->stepped($admin)->delete(route('users.destroy', $strong))->assertRedirect();
        $this->assertSoftDeleted($strong);

        // ولا يصير الحذفُ طريقاً: بريدُ المحذوف لا يُعاد استعمالُه من أيّ باب
        $other = $this->person('other', ['tasks' => ['v' => 1]]);
        $this->stepped($admin)->post(route('users.store'), ['name' => 'بديل', 'email' => $strong->email, 'password' => 'Taken!2026xyz',
            'role_id' => $plain->id, 'status' => 'نشط'])->assertSessionHasErrors('email');
        $this->save($admin, $other, ['email' => $strong->email])->assertSessionHasErrors('email');
        $emp = Employee::create(['name' => 'ملفّ بديل', 'email' => 'file@test.local', 'status' => 'نشط']);
        $emp->forceFill(['user_id' => $other->id, 'email' => $strong->email])->saveQuietly();
        $this->stepped($admin)->post(route('staff.align', $emp))->assertRedirect();
        $this->assertSame('other@test.local', $other->fresh()->email);
        $emp->forceFill(['user_id' => null])->saveQuietly();
        $this->stepped($admin)->post(route('staff.account', $emp), ['role_id' => $plain->id])->assertSessionHasErrors('email');
        $this->assertSame(1, User::withTrashed()->where('email', $strong->email)->count());

        // والاستعادةُ لا تفتح ما مُنع
        $this->put(route('users.update', $strong), ['password' => 'Taken!2026xyz'])->assertNotFound();
        $this->stepped($admin)->post(route('users.restore', $strong->id))->assertRedirect();
        $this->assertSame([], $this->opened($admin, $strong));
    }

    /** ولا يرفع المديرُ حدودَ دخوله هو: مهلتُه وعناوينُه وضعها غيرُه */
    public function test_a_user_admin_does_not_lift_their_own_limits(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['expires_at' => '2027-06-30', 'allowed_ips' => '127.0.0.1'])->saveQuietly();

        $this->save($admin, $admin, ['expires_at' => ''])->assertForbidden();
        $this->save($admin, $admin, ['allowed_ips' => ''])->assertForbidden();
        $this->save($admin, $admin, ['phone' => '5551'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['2027-06-30', '127.0.0.1', '5551'],
            [substr((string) $admin->fresh()->expires_at, 0, 10), $admin->fresh()->allowed_ips, $admin->fresh()->phone]);
    }

    // ── ٣ · المخرج ──

    public function test_the_refusal_names_a_way_out_that_works_for_that_account(): void
    {
        $admin = $this->admin();
        $strong = $this->person('payer', ['payroll' => ['v' => 1]]);
        $says = fn (): string => $this->save($admin, $strong, ['password' => 'Taken!2026xyz'])->assertForbidden()->getContent();

        // بريدٌ غيرُ مضبوط، أو استعادةٌ مطفأة، أو حسابٌ موقوف: لا يُوعَد بما لا يعمل
        $this->assertStringNotContainsString('نسيت كلمة المرور', $says());
        config(['mail.default' => 'smtp']);
        $this->assertStringContainsString('نسيت كلمة المرور', $says());
        $this->hubSetting('auth.pw_reset_on', '0');
        $this->assertStringNotContainsString('نسيت كلمة المرور', $says());
        $this->hubSetting('auth.pw_reset_on', '1');
        $strong->update(['status' => User::STATUS_SUSPENDED]);
        $this->assertStringNotContainsString('نسيت كلمة المرور', $says());
        $strong->update(['status' => User::STATUS_ACTIVE]);

        // وحين يُذكر فهو يعمل لهذا الحساب، ولو كان مقفولاً
        $this->lock($strong)->forceFill(['totp_enabled' => false])->saveQuietly();
        auth()->logout();
        $this->flushSession();
        $this->post(route('password.email'), ['email' => $strong->email])->assertSessionHasNoErrors();
        $text = (string) OutboxMessage::where('kind', 'password_reset')->where('target', $strong->email)->orderByDesc('id')->value('text');
        $this->assertSame(1, preg_match('#/password/reset/([A-Za-z0-9]+)#', $text, $m));
        $this->post(route('password.update'), ['token' => $m[1], 'email' => $strong->email,
            'password' => 'Mine!2026xyz', 'password_confirmation' => 'Mine!2026xyz'])->assertSessionHasNoErrors();
        $this->post(route('login'), ['email' => $strong->email, 'password' => 'Mine!2026xyz']);
        $this->assertSame($strong->id, auth()->id());
    }

    // ── ٤ · الشاشة لا تعرض ما لا يُقبل ──

    public function test_the_form_offers_only_what_the_server_accepts(): void
    {
        $admin = $this->admin([$this->a]);
        $strong = $this->lock($this->person('payer', ['payroll' => ['v' => 1]], [$this->a]));
        $this->stepped($admin)->get(route('users.edit', $strong))->assertOk()
            ->assertSee('مسيّرات الرواتب')->assertDontSee('name="password"', false)
            ->assertDontSee(route('users.twofa.off', $strong), false)->assertDontSee(route('users.unlock', $strong), false)
            ->assertSee('name="phone"', false)->assertSee('name="status"', false);

        // حسابٌ عاديّ: كلُّ شيءٍ له، وشركاتُ المدير وحدَها هي المعروضة
        $plain = $this->lock($this->person('plain', ['tasks' => ['v' => 1]], [$this->a]));
        $this->get(route('users.edit', $plain))->assertOk()->assertSee('name="password"', false)
            ->assertSee(route('users.twofa.off', $plain), false)->assertSee(route('users.unlock', $plain), false)
            ->assertSee('شركة ألف')->assertDontSee('شركة باء');

        // والقائمةُ: لا زرَّ تعديلٍ ولا حذفٍ لحسابٍ في شركةٍ أخرى ولا لمالك
        $foreign = $this->person('foreign', ['tasks' => ['v' => 1]], [$this->b]);
        $this->get(route('users.index'))->assertOk()->assertSee(route('users.edit', $plain), false)
            ->assertDontSee(route('users.edit', $foreign), false)->assertDontSee(route('users.edit', $this->owner), false);
    }

    // ── ٥ · الشركات ──

    public function test_companies_the_admin_does_not_see_are_part_of_the_account(): void
    {
        $admin = $this->admin([$this->a]);
        $tasks = ['tasks' => ['v' => 1]];
        $this->assertCount(4, $this->opened($admin, $this->person('same', $tasks, [$this->a])));
        $this->assertSame([], $this->opened($admin, $this->person('both', $tasks, [$this->a, $this->b])));
        $this->assertSame([], $this->opened($admin, $this->person('everything', $tasks)));
        // ومن يرى كلَّ الشركات لا ينقصه شيء
        $this->assertCount(4, $this->opened($this->admin(), $this->person('every2', $tasks)));
    }

    public function test_a_company_admin_changes_only_their_own_companies_on_an_account(): void
    {
        $c = Company::create(['name_ar' => 'شركة جيم', 'status' => 'نشطة']);
        $admin = $this->admin([$this->a, $c]);
        $both = $this->person('both', ['tasks' => ['v' => 1]], [$this->a, $this->b]);
        $now = fn (User $u): array => collect((array) $u->fresh()->companies)->sort()->values()->all();
        $ids = fn (Company ...$cs): array => collect($cs)->pluck('id')->sort()->values()->all();

        // ما ليس في نطاقه يبقى كما هو: لا يُنزع بغيابه عن النموذج، ولا يُضاف بإرساله
        $this->save($admin, $both, ['phone' => '5551', 'companies' => [$this->a->id]])->assertSessionHasNoErrors();
        $this->assertSame($ids($this->a, $this->b), $now($both), 'نُزعت شركةٌ لا يراها المدير');
        $this->save($admin, $both, ['companies' => [$c->id]])->assertSessionHasNoErrors();
        $this->assertSame($ids($this->b, $c), $now($both));
        $only = $this->person('only', ['tasks' => ['v' => 1]], [$this->a]);
        $this->save($admin, $only, ['companies' => [$this->a->id, $this->b->id]])->assertSessionHasNoErrors();
        $this->assertSame($ids($this->a), $now($only), 'أُضيفت شركةٌ لا يراها المدير');

        // إفراغُها كلِّها يعني «كل الشركات»، وليس له أن يمنحها
        $this->save($admin, $only, ['companies' => []])->assertSessionHasErrors('companies');
        $this->assertSame($ids($this->a), $now($only));

        // وحسابٌ بلا حصرٍ يبقى بلا حصر
        $every = $this->person('everything', ['tasks' => ['v' => 1]]);
        $this->save($admin, $every, ['phone' => '5552', 'companies' => [$this->a->id]])->assertSessionHasNoErrors();
        $this->assertSame(['5552', []], [$every->fresh()->phone, $now($every)], 'حُصر حسابٌ كان يرى كل الشركات');
    }

    public function test_an_account_of_other_companies_only_is_left_alone(): void
    {
        $admin = $this->admin([$this->a]);
        $foreign = $this->person('foreign', ['tasks' => ['v' => 1]], [$this->b]);
        $this->stepped($admin)->get(route('users.edit', $foreign))->assertForbidden();
        $this->save($admin, $foreign, ['phone' => '5551'])->assertForbidden();
        $this->save($admin, $foreign, ['status' => User::STATUS_SUSPENDED])->assertForbidden();
        $this->stepped($admin)->delete(route('users.destroy', $foreign))->assertForbidden();
        $this->assertSame([], $this->opened($admin, $foreign));
        $this->assertSame([null, 'نشط', null], [$foreign->fresh()->phone, $foreign->fresh()->status, $foreign->fresh()->deleted_at]);

        $foreign->delete();
        $this->stepped($admin)->post(route('users.restore', $foreign->id))->assertForbidden();
        $this->get(route('users.index', ['trash' => 1]))->assertOk()->assertDontSee(route('users.restore', $foreign->id), false);
        $this->assertSoftDeleted($foreign);
    }

    /** كلُّ بابٍ يفتح حساباً: المديرُ المحصور لا يصنع حساباً يرى ما لا يراه هو */
    public function test_a_company_admin_never_opens_an_account_that_sees_every_company(): void
    {
        $admin = $this->admin([$this->a]);
        $role = $this->person('plain', ['tasks' => ['v' => 1]])->role;
        $emp = Employee::create(['name' => 'موظف', 'email' => 'e1@test.local', 'status' => 'نشط', 'company_id' => $this->a->id]);
        $c = Candidate::create(['name' => 'مرشّح', 'job' => 'مطوّر', 'email' => 'e2@test.local', 'stage' => 'مقابلة', 'company_id' => $this->a->id]);

        $this->stepped($admin)->post(route('staff.account', $emp), ['role_id' => $role->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->stepped($admin)->post(route('recruit.hire', $c), ['role_id' => $role->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->stepped($admin)->post(route('m.store', 'hr'), ['name' => 'ثالث', 'email' => 'e3@test.local', 'status' => 'نشط',
            'companyId' => $this->a->id, '_make_account' => '1', '_account_role' => $role->id])->assertRedirect()->assertSessionHasNoErrors();
        // وشاشةُ المستخدمين إن أُرسلت لها شركةٌ ليست من شركاته
        $this->stepped($admin)->post(route('users.store'), ['name' => 'رابع', 'email' => 'e4@test.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'companies' => [$this->b->id]])->assertRedirect()->assertSessionHasNoErrors();

        foreach (['e1' => 'ملف الموظف', 'e2' => 'التعيين', 'e3' => 'نموذج الموظف', 'e4' => 'شاشة المستخدمين'] as $mail => $door) {
            $this->assertSame([$this->a->id], (array) User::where('email', $mail . '@test.local')->sole()->companies, "حسابٌ يرى كل الشركات من {$door}");
        }
        // ومن يرى الكلَّ يفتح كما كان
        $emp2 = Employee::create(['name' => 'موظف٢', 'email' => 'e5@test.local', 'status' => 'نشط']);
        $this->stepped($this->owner)->post(route('staff.account', $emp2), ['role_id' => $role->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEmpty(User::where('email', 'e5@test.local')->sole()->companies);
    }

    /** وحسابُ عميلٍ يفتح بوّابتَه: فمن لا يرى العميلَ لا يأخذه */
    public function test_a_client_account_of_an_unseen_client_is_not_taken_over(): void
    {
        $portal = function (string $name, Company $co): User {
            $u = User::create(['name' => $name, 'email' => $name . '@test.local', 'password' => 'Secret!2026x', 'status' => 'نشط',
                'account_type' => 'client', 'password_changed_at' => now(), 'role_id' => $this->person('portal-' . $name)->role_id]);
            ClientMembership::create(['client_id' => Client::create(['name' => 'عميل ' . $name, 'company_id' => $co->id])->id,
                'user_id' => $u->id, 'role' => 'owner', 'status' => 'active']);

            return $u;
        };
        $admin = $this->admin([$this->a]);
        [$near, $far, $far2] = [$portal('near', $this->a), $portal('far', $this->b), $portal('far2', $this->b)];
        $this->assertCount(4, $this->opened($admin, $near));
        $this->assertSame([], $this->opened($admin, $far));
        $this->assertCount(4, $this->opened($this->admin(), $far2));

        // ولا يعدّله ولا يوقفه ولا يحذفه: عميلُه في شركةٍ أخرى. ولا يُعرض له ذلك زرّاً
        $this->save($admin, $near, ['phone' => '5551'])->assertSessionHasNoErrors()->assertRedirect();
        $this->save($admin, $far, ['phone' => '5551', 'status' => User::STATUS_SUSPENDED])->assertForbidden();
        $this->stepped($admin)->delete(route('users.destroy', $far))->assertForbidden();
        $this->assertSame(['5551', null, 'نشط'], [$near->fresh()->phone, $far->fresh()->phone, $far->fresh()->status]);
        $this->stepped($admin)->get(route('users.index'))->assertOk()
            ->assertSee(route('users.edit', $near), false)->assertDontSee(route('users.edit', $far), false);
        // ومدعوٌّ لم يفعّل حسابَه بعد يديره من يرى عميلَه
        ClientMembership::where('user_id', $near->id)->update(['status' => 'invited']);
        $this->save($admin, $near, ['phone' => '5552'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('5552', $near->fresh()->phone);
    }

    /** ومن حُصر من الموظفين بعملاءَ بأعيانهم لا يأخذ حسابَ من يرى غيرَهم */
    public function test_an_admin_limited_to_clients_does_not_take_a_wider_account(): void
    {
        $limit = fn (User $u, Client $c) => ClientMembership::create(['client_id' => $c->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active']);
        [$one, $two] = [Client::create(['name' => 'عميل أوّل']), Client::create(['name' => 'عميل ثانٍ'])];
        $limit($admin = $this->admin(), $one);
        $limit($same = $this->person('same-client', ['tasks' => ['v' => 1]]), $one);
        $limit($other = $this->person('other-client', ['tasks' => ['v' => 1]]), $two);

        $this->assertCount(4, $this->opened($admin, $same));
        $this->assertSame([], $this->opened($admin, $other));
        $this->assertSame([], $this->opened($admin, $this->person('every-client', ['tasks' => ['v' => 1]])));
    }

    /** حسابٌ يُفتح ببريدِ ملفٍّ ينتظر يُربط به ويرى صاحبُه قسائمَه — فلا يُربط المحصورُ بملفٍّ في شركةٍ لا يراها */
    public function test_a_company_admin_does_not_reach_an_unseen_staff_file_by_its_email(): void
    {
        $file = fn (string $mail, Company $co) => Employee::create(['name' => 'صاحبُ الملف', 'email' => $mail, 'status' => 'نشط', 'company_id' => $co->id]);
        $role = $this->person('plain', ['tasks' => ['v' => 1]])->role_id;
        $open = fn (User $by, string $mail, array $more = []) => $this->stepped($by)->post(route('users.store'), $more + ['name' => 'جديد',
            'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role, 'status' => 'نشط'])->assertRedirect()->assertSessionHasNoErrors();
        $admin = $this->admin([$this->a]);

        [$mine, $theirs, $asked] = [$file('w1@test.local', $this->a), $file('w2@test.local', $this->b), $file('w3@test.local', $this->b)];
        $open($admin, 'w1@test.local');
        $open($admin, 'w2@test.local');
        $open($admin, 'w3@test.local', ['_make_employee' => '1']);
        $this->assertNotNull($mine->fresh()->user_id, 'ملفٌّ في شركته يُربط كما كان');
        $this->assertSame([null, null], [$theirs->fresh()->user_id, $asked->fresh()->user_id], 'رُبط حسابٌ بيده بملفٍّ لا يراه');

        $late = $file('w4@test.local', $this->b);
        $open($this->owner, 'w4@test.local');
        $this->assertNotNull($late->fresh()->user_id);
    }

    // ── ٦ · ما يقرؤه الحسابُ فعلاً ──

    /** حسابٌ على دور «عضو فريق» كما يُسلَّم مع النظام */
    private function member(string $name): User
    {
        if (! Role::where('name', 'عضو فريق')->exists()) $this->seed(CoreSeeder::class);

        return User::create(['name' => 'شخص ' . $name, 'email' => $name . '@test.local', 'password' => 'Secret!2026x', 'status' => 'نشط',
            'role_id' => Role::where('name', 'عضو فريق')->orderBy('id')->value('id'), 'password_changed_at' => now()]);
    }

    /**
     * دورُ «عضو فريق» يحمل «عرض» الرواتب والخزنة ونطاقُه مشاريعُه: على تنصيبٍ جديد لا يقرأ منهما سطراً، فإعادةُ كلمته
     * عملُ إدارة المستخدمين. ومتى كان في مشاريعه مسيّرٌ أو سرٌّ يقرؤه صار فيه ما لا يملكه المدير.
     */
    public function test_a_project_bound_account_is_stronger_only_by_what_it_reads(): void
    {
        $admin = $this->admin();
        $run = PayrollRun::create(['name' => 'مسيّر نوفمبر', 'month' => '2026-11', 'status' => 'مسودة']);
        $secret = VaultSecret::create(['title' => 'مفتاحُ الخادم', 'type' => 'كلمة مرور', 'secret_cipher' => 'x1y2z3']);

        $member = $this->member('member');
        $this->assertTrue(hub_can($member, 'payroll', 'v') && hub_can($member, 'vault', 'v'), 'الدورُ المُسلَّم لا يحمل ما يُختبر');
        $this->assertCount(4, $this->opened($admin, $member), 'مُنعت إعادةُ كلمة موظفٍ عاديّ على تنصيبٍ جديد');
        $this->stepped($admin)->get(route('users.edit', $member))->assertOk()->assertSee('name="password"', false);

        foreach ([[$run, 'مسيّرات الرواتب'], [$secret, 'الخزنة']] as [$row, $where]) {
            $one = $this->member('reader-' . $row->getTable());
            $row->forceFill(['project_id' => Project::create(['name' => 'مشروع ' . $where, 'members' => [$one->id]])->id])->save();
            $this->assertSame([], $this->opened($admin, $one), "أُخذ حسابٌ يقرأ {$where}");
            $this->stepped($admin)->get(route('users.edit', $one))->assertOk()->assertSee($where)->assertDontSee('name="password"', false);
        }

        // والكتابةُ والاعتمادُ يُحسبان بلا سؤال: أوّلُ سجلٍّ يكتبه يقرؤه
        foreach (['add' => ['payroll' => ['v' => 1, 'a' => 1]], 'sign' => ['payroll' => ['v' => 1, 'approve' => 1]],
            'edit' => ['vault' => ['v' => 1, 'e' => 1]]] as $name => $matrix) {
            $this->assertSame([], $this->opened($admin, $this->person($name, $matrix, [], [], ['role' => ['scope' => 'proj']])), $name);
        }
    }

    /** والسؤالُ عند الحفظ وفي النموذج: لا يزيد استعلاماً لكلّ صفٍّ في قائمة الحسابات ولا في شاشة الموظفين */
    public function test_the_lists_do_not_ask_the_database_once_per_account(): void
    {
        $this->travelTo(now()->startOfMinute());   // دقيقةٌ جديدةٌ بين العدّين تزيد استعلاماً
        $asked = function (User $by, string $url): int {
            $this->stepped($by)->get($url)->assertOk();            // ما يُحفظ لأوّل طلبٍ لا يُحسب
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->stepped($by)->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $rows = function (int $from, int $to): void {
            for ($i = $from; $i <= $to; $i++) {
                ($u = $this->member('row' . $i))->forceFill(['companies' => [$this->a->id]])->saveQuietly();
                Employee::create(['name' => 'ملفّ ' . $i, 'email' => $u->email, 'status' => 'نشط', 'company_id' => $this->a->id])
                    ->forceFill(['user_id' => $u->id, 'email' => 'new-' . $u->email])->saveQuietly();
            }
        };
        $doors = [];
        $rows(1, 2);
        foreach (['يرى الكل' => $this->admin(), 'محصور' => $this->admin([$this->a])] as $who => $by) {
            foreach (['users.index', 'staff.index'] as $door) $doors["{$door} {$who}"] = [$by, route($door), $asked($by, route($door))];
        }
        $rows(3, 9);
        foreach ($doors as $name => [$by, $url, $few]) {
            $this->assertSame($few, $asked($by, $url), "استعلامٌ لكلِّ صفٍّ في {$name}");
        }
    }

    // ── ٧ · حسابُك وملفُّك ──

    /** يفكّ ملفَّه، ثم يكتب بريدَه في ملفّ زميله، ثم يفتح وثائقَه: خطوةٌ تُردّ وخطوةٌ تُحفظ ولا تربط */
    public function test_nobody_links_or_unlinks_their_own_account(): void
    {
        $all = ['hr' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'staffAccounts' => 1], 'tasks' => ['v' => 1]];
        $me = $this->person('me', $all);
        $mine = Employee::create(['name' => 'ملفّي', 'email' => $me->email, 'status' => 'نشط']);
        $mate = Employee::create(['name' => 'زميلي', 'email' => 'mate@test.local', 'status' => 'نشط']);
        $slip = Attachment::create(['module' => 'hr', 'record_id' => $mate->id, 'kind' => 'other', 'disk' => 'local', 'path' => 'hub/slip.pdf',
            'original_name' => 'قسيمة راتب نوفمبر.pdf', 'mime' => 'application/pdf', 'size' => 15, 'av_status' => 'clean', 'uploaded_by' => $this->owner->id]);
        $this->assertSame($me->id, $mine->user_id);
        $form = fn (Employee $e, array $with): array => $with + ['name' => $e->name, 'email' => $e->email, 'status' => $e->status, 'userId' => $e->user_id];
        $token = ['Authorization' => 'Bearer ' . $this->apiToken($me)];

        // ١ · لا يفكّ ملفَّه من أيّ باب: حسابٌ بلا ملفٍّ يبقى حيّاً بعد انتهاء خدمته
        $said = $this->stepped($me)->post(route('staff.unlink', $mine))->assertForbidden()->getContent();
        $this->assertStringContainsString('مالكُ النظام', $said, 'الرفضُ لا يقول من يفعلها');
        $this->stepped($me)->put(route('m.update', ['hr', $mine]), $form($mine, ['userId' => '']))->assertForbidden();
        $this->stepped($me)->delete(route('m.destroy', ['hr', $mine]))->assertForbidden();
        $this->putJson("/api/v1/hr/{$mine->id}", ['name' => $mine->name, 'userId' => null], $token)->assertForbidden();
        $this->assertSame([$me->id, null], [$mine->fresh()->user_id, $mine->fresh()->deleted_at]);
        $this->assertDatabaseMissing('audits', ['action' => 'فكّ ربط ملف وظيفي', 'record_id' => $mine->id]);

        // ٢ · ولو كان حسابُه بلا ملفٍّ أصلاً لم يربطه بملفّ زميله
        $mine->forceFill(['user_id' => null, 'email' => 'old-me@test.local'])->saveQuietly();
        $this->stepped($me)->post(route('staff.link', $mate), ['user_id' => $me->id])->assertForbidden();
        $this->stepped($me)->put(route('m.update', ['hr', $mate]), $form($mate, ['userId' => $me->id]))->assertForbidden();
        $this->putJson("/api/v1/hr/{$mate->id}", ['name' => $mate->name, 'userId' => $me->id], $token)->assertForbidden();
        $this->stepped($me)->post(route('staff.file', $me))->assertForbidden();

        // ٣ · والربطُ بالبريد لا يُسقط الحفظ: يُكتب البريدُ ولا يُربط، ويُقال ذلك
        $this->stepped($me)->put(route('m.update', ['hr', $mate]), $form($mate, ['email' => $me->email]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$me->email, null], [$mate->fresh()->email, $mate->fresh()->user_id]);
        $this->stepped($me)->post(route('staff.account', $mate), ['role_id' => $this->person('plain')->role_id])->assertSessionHasErrors('email');
        $this->assertNull($mate->fresh()->user_id, 'رُبط حسابُه بملفّ زميله من باب فتح الحساب');
        $mate->refresh()->forceFill(['email' => 'mate@test.local'])->saveQuietly();

        $this->stepped($me)->post(route('m.store', 'hr'), ['name' => 'ملفٌّ ثانٍ', 'email' => $me->email, 'status' => 'نشط'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('warn', fn ($t) => str_contains((string) $t, 'مالكُ النظام'));
        $second = Employee::where('name', 'ملفٌّ ثانٍ')->sole();
        $this->assertNull($second->user_id);
        $second->forceFill(['email' => null])->saveQuietly();
        $this->postJson('/api/v1/hr', ['name' => 'ملفٌّ ثالث', 'email' => $me->email, 'status' => 'نشط'], $token)->assertCreated();
        $this->assertNull(Employee::where('name', 'ملفٌّ ثالث')->sole()->user_id);
        $this->assertSame(1, HubNotification::where('user_id', $me->id)->where('text', 'LIKE', '%ملفٌّ ثالث%')->count(), 'تخطّى الربطَ ولم يقله');

        // ٤ · فلا يصل إلى وثائق زميله
        $this->stepped($me)->get(route('portal.me'))->assertOk()->assertDontSee('قسيمة راتب نوفمبر');
        $this->get(route('portal.doc.dl', $slip))->assertNotFound();

        // ٥ · ويفعلها غيرُه، والمالكُ لنفسه
        $this->stepped($this->person('hr2', $all))->post(route('staff.link', $mine), ['user_id' => $me->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($me->id, $mine->fresh()->user_id);
        $own = Employee::create(['name' => 'ملفُّ المالك', 'email' => 'o@test.local', 'status' => 'نشط']);
        $this->stepped($this->owner)->post(route('staff.link', $own), ['user_id' => $this->owner->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->stepped($this->owner)->post(route('staff.unlink', $own))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($own->fresh()->user_id);
    }

    /** والشاشةُ لا تعرض عليه ما يُردّ */
    public function test_the_staff_screen_does_not_offer_your_own_link(): void
    {
        $me = $this->person('me', ['hr' => ['v' => 1, 'a' => 1, 'e' => 1, 'staffAccounts' => 1]]);
        $mate = Employee::create(['name' => 'زميلي', 'email' => 'mate@test.local', 'status' => 'نشط']);
        $free = $this->person('free');
        $page = fn (User $by) => $this->stepped($by)->get(route('staff.index'))->assertOk();
        $page($me)->assertDontSee(route('staff.file', $me), false)->assertDontSee('<option value="' . $me->id . '"', false)
            ->assertSee(route('staff.file', $free), false)->assertSee('<option value="' . $free->id . '"', false);
        $page($this->owner)->assertSee(route('staff.file', $me), false);

        $mate->forceFill(['user_id' => $me->id])->saveQuietly();
        $page($me)->assertDontSee(route('staff.unlink', $mate), false);
        $page($this->owner)->assertSee(route('staff.unlink', $mate), false);
    }

    // ── ٨ · ما يبقى كما كان ──

    /** انتهاءُ خدمة محاسبٍ يوقف حسابَه ولو كان من يحفظ الملفَّ لا يرى الرواتب */
    public function test_ending_service_still_closes_the_account_of_a_stronger_person(): void
    {
        $hr = $this->person('hr', ['hr' => ['v' => 1, 'a' => 1, 'e' => 1]]);
        $payer = $this->person('payer', ['payroll' => ['v' => 1, 'e' => 1]]);
        $emp = Employee::create(['name' => 'محاسب', 'email' => 'accountant@test.local', 'status' => 'نشط']);

        $this->stepped($hr)->post(route('staff.link', $emp), ['user_id' => $payer->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($payer->id, $emp->fresh()->user_id);
        $this->actingAs($hr);
        $emp->fresh()->update(['status' => 'منتهية خدمته']);
        $this->assertFalse($payer->fresh()->isActive(), 'خدمةٌ انتهت وحسابٌ حيّ');
        $emp->fresh()->update(['status' => 'نشط']);
        $this->assertTrue($payer->fresh()->isActive());
    }

    /** الأبوابُ العامّة لا تعرف وحدةَ المستخدمين: ٤٠٤ حتى للمالك */
    public function test_the_generic_doors_never_reach_an_account(): void
    {
        $u = $this->person('plain', ['tasks' => ['v' => 1]]);
        $body = ['name' => 'x', 'email' => 'taken@test.local', 'password' => 'Taken!2026xyz', 'companies' => [], 'allowed_ips' => ''];
        $token = ['Authorization' => 'Bearer ' . $this->apiToken($this->owner)];
        foreach ([['POST', '/api/v1/users'], ['PUT', "/api/v1/users/{$u->id}"], ['PATCH', "/api/v1/users/{$u->id}"], ['DELETE', "/api/v1/users/{$u->id}"]] as [$verb, $url]) {
            $this->json($verb, $url, $body, $token)->assertNotFound();
        }
        $this->actingAs($this->owner)->get('/m/users/import')->assertNotFound();
        $this->post('/m/users/import/run', $body)->assertNotFound();
        $this->put("/m/users/{$u->id}", $body)->assertNotFound();
        $this->assertSame([$u->email, $u->password], [$u->fresh()->email, $u->fresh()->password]);
    }
}
