<?php

namespace Tests\Feature\Platform;

use App\Http\Controllers\Web\PasswordResetController;
use App\Models\AccountActivation;
use App\Models\Approval;
use App\Models\ContractSigner;
use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\TwoPeople;
use App\Support\Workforce\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **من يعرف كلمةَ المرور؟** (D-006) — من وضعها لغيره يدخل باسمه حتى يبدّلها صاحبُها.
 * فيُكتب اسمُه عليها، ويُطلب من صاحبها تبديلُها، ولا يُعدّان شخصين في اعتماد (D-035).
 */
class WhoKnowsAPasswordTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const GIVEN = 'Handed-Over-1!x';

    private const OWN = 'Chosen-Alone-2!x';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->admin = $this->with(['users' => 1, 'approve' => 1], 'admin@test.local');
    }

    private function with(array $flags, string $mail): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1]])->all();
        $role = Role::firstOrCreate(['name' => 'دور ' . implode('-', array_keys($flags))], ['scope' => 'all', 'flags' => $flags, 'matrix' => $all]);

        // `password_set_by` فارغ: اختار كلمتَه بنفسه، ولو أُنشئ والإداريُّ داخل
        return User::create(['name' => 'صاحب ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'password_set_by' => null, 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now()]);
    }

    /** @param array<string, mixed> $more */
    private function form(User $u, array $more = []): array
    {
        return $more + ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'status' => $u->status];
    }

    private function gives(User $to, User $by, bool $ask = true): User
    {
        $this->actingAs($by)->put(route('users.update', $to), $this->form($to, ['password' => self::GIVEN, '_ask_change' => $ask ? '1' : '0']))
            ->assertSessionHasNoErrors()->assertRedirect(route('users.index'));

        return $to->refresh();
    }

    private function choosesOwn(User $u): User
    {
        $this->actingAs($u)->put('/profile/password', ['current' => self::GIVEN, 'password' => self::OWN, 'password_confirmation' => self::OWN])->assertSessionHasNoErrors();

        return $u->refresh();
    }

    // ── من وضعها، ومتى تزول معرفتُه بها ──

    public function test_a_password_set_for_somebody_says_who_set_it_until_they_choose_their_own(): void
    {
        $u = $this->gives($this->employee, $this->admin);
        $this->assertSame((string) $this->admin->id, $u->password_set_by);
        $this->assertTrue(Staff::mustChangePassword($u));

        // الفاعلُ في السجلّ، والكلمةُ ليست فيه
        $row = DB::table('audits')->where('action', 'إعادة تعيين كلمة مرور')->where('record_id', $u->id)->first();
        $this->assertSame((string) $this->admin->id, (string) $row->user_id);
        $this->assertSame(0, DB::table('audits')->where('after', 'like', '%' . self::GIVEN . '%')->count());

        // لا يعمل بها على الويب ولا يدخل بها من الهاتف قبل أن يبدّلها
        $this->actingAs($u)->get('/')->assertRedirect(route('profile.edit'));
        $this->mobileLoginRequest($u->email, self::GIVEN)->assertStatus(428)->assertJsonPath('details.policy', 'must_change_password');

        $u = $this->choosesOwn($u);
        $this->assertSame([null, false], [$u->password_set_by, (bool) $u->must_change_password]);
        $this->actingAs($u)->get('/')->assertOk();
        $this->mobileLoginRequest($u->email, self::OWN)->assertOk();
    }

    public function test_who_set_it_may_leave_it_and_it_still_says_who_knows_it(): void
    {
        $u = $this->gives($this->employee, $this->admin, ask: false);
        $this->assertFalse(Staff::mustChangePassword($u));
        $this->actingAs($u)->get('/')->assertOk();
        $this->assertSame((string) $this->admin->id, $u->password_set_by);

        // ومن لا يرسل الخانةَ (بابٌ قديم) كما كان: لا إلزام
        $v = $this->viewer;
        $this->actingAs($this->admin)->put(route('users.update', $v), $this->form($v, ['password' => self::GIVEN]))->assertSessionHasNoErrors();
        $this->assertSame([(string) $this->admin->id, false], [$v->refresh()->password_set_by, Staff::mustChangePassword($v)]);

        // وحفظٌ بلا كلمةٍ لا يمسّ شيئاً
        $this->put(route('users.update', $u), $this->form($u, ['phone' => '555', '_ask_change' => '1']))->assertSessionHasNoErrors();
        $this->assertSame([(string) $this->admin->id, false], [$u->refresh()->password_set_by, Staff::mustChangePassword($u)]);
    }

    public function test_a_temporary_password_reset_by_an_admin_who_does_not_ask_lets_them_in(): void
    {
        $u = $this->employee;
        $u->forceFill(['must_change_password' => true, 'password_changed_at' => null])->save();
        $this->assertTrue(Staff::mustChangePassword($u));

        $this->assertFalse(Staff::mustChangePassword($this->gives($u, $this->admin, ask: false)));
    }

    public function test_an_admin_who_sets_their_own_password_from_the_users_screen_is_nobody_else(): void
    {
        $a = $this->gives($this->admin, $this->admin);
        $this->assertSame([null, false], [$a->password_set_by, Staff::mustChangePassword($a)]);

        $this->get(route('users.edit', $a))->assertOk()->assertDontSee('_ask_change', false);
        $this->get(route('users.edit', $this->employee))->assertOk()->assertSee('_ask_change', false);
    }

    public function test_an_account_opened_by_somebody_says_who_opened_it(): void
    {
        $this->actingAs($this->admin)->post(route('users.store'), ['name' => 'جديد', 'email' => 'new@test.local', 'role_id' => $this->viewer->role_id,
            'status' => 'نشط', 'password' => self::GIVEN, '_ask_change' => '1'])->assertSessionHasNoErrors();
        $u = User::where('email', 'new@test.local')->firstOrFail();
        $this->assertSame([(string) $this->admin->id, (string) $this->admin->id, true], [$u->made_by, $u->password_set_by, Staff::mustChangePassword($u)]);

        // وفتحُه من ملفّ الموظف كذلك
        $emp = Employee::create(['name' => 'موظف', 'email' => 'staff@test.local', 'status' => 'نشط']);
        $this->actingAs($this->owner)->post('/staff/' . $emp->id . '/account', ['role_id' => $this->viewer->role_id]);
        $s = User::where('email', 'staff@test.local')->firstOrFail();
        $this->assertSame([(string) $this->owner->id, (string) $this->owner->id, true], [$s->made_by, $s->password_set_by, Staff::mustChangePassword($s)]);

        // ويبقى فاتحُه مكتوباً بعد أن يبدّل كلمتَه
        $u = $this->choosesOwn($u);
        $this->assertSame([(string) $this->admin->id, null], [$u->made_by, $u->password_set_by]);
    }

    /** حسابُ عميلٍ يُفتح بكلمةٍ عشوائيةٍ لا يعرفها أحد، ثم يضع هو كلمتَه */
    public function test_a_client_account_opened_with_a_password_nobody_knows(): void
    {
        $this->actingAs($this->admin);
        [$u] = AccountActivation::provisionClient(['name' => 'عميل', 'email' => 'client@test.local', 'role_id' => null]);
        $this->assertSame([(string) $this->admin->id, null], [$u->refresh()->made_by, $u->password_set_by]);

        // ولو أعادها إداريٌّ ثم فعّل العميلُ حسابَه: يزول أثرُها
        $u->forceFill(['password_set_by' => $this->admin->id, 'must_change_password' => true])->save();
        auth()->logout();
        [, $token] = AccountActivation::issue($u);
        $this->withSession(["activate.ok.{$token}" => true])
            ->post(route('activate.set', $token), ['password' => self::OWN, 'password_confirmation' => self::OWN]);
        $this->assertSame([null, false], [$u->refresh()->password_set_by, (bool) $u->must_change_password]);
    }

    public function test_the_reset_link_in_the_mail_is_the_holders_own_choice(): void
    {
        $u = $this->gives($this->employee, $this->admin);
        auth()->logout();
        $token = Password::broker()->createToken($u);
        $this->post(route('password.update'), ['token' => $token, 'email' => $u->email, 'password' => self::OWN, 'password_confirmation' => self::OWN])->assertRedirect(route('login'));

        $u->refresh();
        $this->assertSame([null, false], [$u->password_set_by, Staff::mustChangePassword($u)]);
    }

    /** الإطارُ يعيد تجزئةَ الكلمة عند الدخول إن تغيّرت كلفتُها: الكلمةُ نفسُها، فمن يعرفها يبقى */
    public function test_signing_in_does_not_make_the_password_theirs(): void
    {
        $u = $this->gives($this->employee, $this->admin, ask: false);
        DB::table('users')->where('id', $u->id)->update(['password' => password_hash(self::GIVEN, PASSWORD_BCRYPT, ['cost' => 5])]);
        auth()->logout();
        $before = $u->refresh()->password;
        $this->post(route('login.attempt'), ['email' => $u->email, 'password' => self::GIVEN]);

        $u->refresh();
        $this->assertNotSame($before, $u->password, 'لم يُعَد تجزيءُ الكلمة، فالاختبارُ لا يقيس شيئاً');
        $this->assertSame((string) $this->admin->id, $u->password_set_by);
    }

    // ── ما يُعرض ──

    public function test_the_account_page_says_who_knows_it(): void
    {
        $u = $this->gives($this->employee, $this->admin);
        $this->actingAs($this->owner)->get(route('users.edit', $u))->assertOk()->assertSee('وضعها ' . $this->admin->name . ' ولم يبدّلها صاحبُها بعد');

        $this->choosesOwn($u);
        $this->actingAs($this->owner)->get(route('users.edit', $u))->assertOk()->assertDontSee('ولم يبدّلها صاحبُها بعد');
    }

    // ── حسابان يدخل بهما شخصٌ واحدٌ ليسا شخصين ──

    private function request(User $by): Approval
    {
        $ap = Approval::create(['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $by->id, 'chain' => User::pluck('id')->all()]);
        $ap->forceFill(['created_by' => $by->id])->saveQuietly();

        return $ap->refresh();
    }

    private function answers(User $u, Approval $ap, string $what = 'approve'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u->fresh())->post("/approvals/{$ap->id}/{$what}");
    }

    public function test_who_knows_the_others_password_is_no_second_person(): void
    {
        $b = $this->with(['approve' => 1], 'b@test.local');
        $this->gives($b, $this->admin, ask: false);

        // من وضع كلمةَ غيره لا يعتمد طلبَه، ولا يعتمد صاحبُ الكلمة طلبَ من وضعها
        $theirs = $this->request($b);
        $mine = $this->request($this->admin);
        $this->answers($this->admin, $theirs)->assertForbidden();
        $this->answers($b, $mine)->assertForbidden();
        $this->assertNull($theirs->refresh()->decided_at ?? $mine->refresh()->decided_at);

        // ويُقال لماذا، قبل أن يُجرَّب
        $this->actingAs($this->admin)->get("/m/approvals/{$theirs->id}")->assertOk()->assertSee('ولم يبدّلها بعد')->assertDontSee(route('approvals.approve', $theirs->id));
        $this->actingAs($b->fresh())->get("/m/approvals/{$mine->id}")->assertOk()->assertSee('بدّلها من ملفك')->assertDontSee(route('approvals.approve', $mine->id));

        // والرفضُ لا يُجيز شيئاً، فهو لمن يحسم
        $this->answers($this->admin, $this->request($b), 'reject')->assertRedirect();

        // ومن سواهما كما كان
        $this->answers($this->with(['approve' => 1], 'c@test.local'), $this->request($b))->assertRedirect();

        // وبعد أن يبدّلها هما شخصان
        $this->choosesOwn($b);
        $this->answers($this->admin, $theirs)->assertRedirect();
        $this->answers($b, $mine)->assertRedirect();
        $this->assertSame(['معتمد', 'معتمد'], [$theirs->refresh()->status, $mine->refresh()->status]);
    }

    public function test_an_owner_decides_and_nobody_with_an_owners_password_decides_for_them(): void
    {
        $b = $this->with(['approve' => 1], 'b@test.local');
        $this->gives($b, $this->owner, ask: false);

        $this->answers($b, $this->request($this->owner))->assertForbidden();
        $this->answers($this->owner, $this->request($b))->assertRedirect();
    }

    public function test_the_phone_says_the_same(): void
    {
        $b = $this->with(['approve' => 1], 'b@test.local');
        $this->gives($b, $this->admin, ask: false);
        $ap = $this->request($b);
        $h = $this->bearer($this->mobileLogin($this->admin, 'inst-who')['access_token']);

        $card = $this->getJson("/api/mobile/v1/approvals/{$ap->id}", $h)->assertOk()->json('data.approval');
        $this->assertFalse($card['can_decide']);
        $this->assertTrue($card['can_reject']);
        $this->assertStringContainsString('ولم يبدّلها بعد', (string) $card['decide_blocked']);
        $this->postJson("/api/mobile/v1/approvals/{$ap->id}/approve", ['seen' => $card['version'], 'seen_digest' => $card['content_digest']], $h + ['Idempotency-Key' => 'k-1'])->assertForbidden();

        $free = $this->getJson('/api/mobile/v1/approvals/' . $this->request($this->employee)->id, $h)->assertOk()->json('data.approval');
        $this->assertSame([true, true, null], [$free['can_decide'], $free['can_reject'], $free['decide_blocked']]);
    }

    public function test_an_order_and_a_payroll_take_two_people_as_well(): void
    {
        $b = $this->with(['approve' => 1], 'b@test.local');
        $this->gives($b, $this->admin, ask: false);
        $po = Purchase::create(['doc_no' => 'PO-1', 'amount' => '120', 'currency' => 'د.ك', 'status' => 'بانتظار الاعتماد', 'date' => now()->toDateString()]);
        $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-12', 'status' => 'مسودة', 'total' => '100', 'currency' => 'د.ك']);
        PayrollLine::create(['run_id' => $run->id, 'emp_id' => Employee::create(['name' => 'موظف', 'status' => 'نشط'])->id, 'basic' => '100', 'net' => '100']);
        foreach ([$po, $run] as $row) $row->forceFill(['created_by' => $b->id, 'meta' => ['prepared_by' => [(string) $b->id]]])->saveQuietly();

        $this->actingAs($this->admin);
        foreach (['purchases' => $po, 'payroll' => $run] as $module => $row) {
            $this->get("/m/{$module}/{$row->id}")->assertOk()->assertSee('ولم يبدّلها بعد');
            $this->post(route("{$module}.act", $row->id), ['do' => 'approve'])->assertForbidden();
            $this->assertFalse(TwoPeople::mayWriteDecided($module, $this->admin, $row->refresh()));
        }
        $this->choosesOwn($b);
        $this->actingAs($this->admin->fresh());
        foreach (['purchases' => $po, 'payroll' => $run] as $module => $row) {
            $this->post(route("{$module}.act", $row->id), ['do' => 'approve'])->assertRedirect();
            $this->assertSame('معتمد', $row->refresh()->status);
        }
    }

    /** وتوقيعُ وثيقة الطلب قرارٌ فيه: لا يعتمد به من لا تقبله الشاشة، ولا برابطٍ يرسله إلى من لا حسابَ له */
    public function test_signing_the_papers_of_a_request_takes_two_people_as_well(): void
    {
        [$b, $c] = [$this->with(['approve' => 1], 'b@test.local'), $this->with(['approve' => 1], 'c@test.local')];
        $this->gives($b, $this->admin, ask: false);
        $say = fn (Approval $ap, User $maker, ?string $mail, string $what = 'approve') => ApprovalService::bySignature($this->paper($ap, $maker, $mail), $what);

        $ap = $this->request($b);
        foreach ([[$this->owner, $this->admin->email], [$this->admin, 'cfo@outside.example'], [$this->admin, null]] as [$maker, $mail]) {
            $r = $say($ap, $maker, $mail);
            $this->assertSame([403, 'signer_one_person'], [$r->status, $r->reason]);
        }
        $this->assertTrue($ap->refresh()->isPending());
        // ومن سواهما كما كان، وإن وقّعاها معاً
        $both = $this->paper($ap, $this->owner, $this->admin->email);
        ContractSigner::create(['request_id' => $both->id, 'name' => 'ثانٍ', 'email' => $c->email, 'role' => 'موقّع', 'order' => 2, 'status' => 'وُقّع', 'token' => Str::random(48)]);
        $this->assertSame(200, ApprovalService::bySignature($both, 'approve')->status);
        $this->assertSame($c->id, $ap->refresh()->decided_by);

        // ورفضُه يُحسب، وبعد أن يبدّلها هما شخصان
        $this->assertSame(['مرفوض', $this->admin->id], [$say($no = $this->request($b), $this->owner, $this->admin->email, 'reject')->approval->status, $no->refresh()->decided_by]);
        $this->choosesOwn($b);
        $this->assertSame(200, $say($yes = $this->request($b), $this->owner, $this->admin->email)->status);
        $this->assertSame($this->admin->id, $yes->refresh()->decided_by);
    }

    /** في السلسلة المتتابعة: خطوةٌ لمن يعرف كلمةَ مرور الطالب لا يأخذها توقيعُه */
    public function test_a_signature_in_turn_takes_two_people_as_well(): void
    {
        $this->hubSetting('approval.chain_ordered', '1');
        [$b, $c] = [$this->with(['approve' => 1], 'b@test.local'), $this->with(['approve' => 1], 'c@test.local')];
        $this->actingAs($b);
        $ap = Approval::create(['title' => 'شراءُ طابعة', 'type' => 'مصروف', 'status' => 'معلّق', 'requested_by' => $b->id, 'chain' => [$this->admin->id, $c->id]]);
        $this->assertSame($this->admin->id, $ap->refresh()->turn_id);
        $this->gives($b, $this->admin, ask: false);

        $r = ApprovalService::bySignature($this->paper($ap, $this->owner, $this->admin->email), 'approve');
        $this->assertSame([403, 'signer_one_person', $this->admin->id], [$r->status, $r->reason, $ap->refresh()->turn_id]);
        $this->choosesOwn($b);
        ApprovalService::bySignature($this->paper($ap, $this->owner, $this->admin->email), 'approve');
        $this->assertSame($c->id, $ap->refresh()->turn_id);
    }

    private function paper(Approval $ap, User $maker, ?string $mail): SignRequest
    {
        $req = SignRequest::create(['title' => 'وثيقةُ الطلب', 'link_module' => 'approvals', 'link_id' => $ap->id, 'mode' => 'متوازٍ', 'body' => 'نص', 'pass' => 'x',
            'token' => Str::random(48), 'verify_code' => Str::random(10), 'doc_hash' => hash('sha256', 'نص'), 'status' => 'وُقّع']);
        $req->forceFill(['created_by' => $maker->id])->saveQuietly();
        ContractSigner::create(['request_id' => $req->id, 'name' => 'الموقّع', 'email' => $mail, 'role' => 'موقّع', 'order' => 1, 'status' => 'وُقّع', 'token' => Str::random(48)]);

        return $req;
    }

    public function test_who_opened_an_account_is_no_second_person_where_the_business_asks_for_that(): void
    {
        [$b, $c] = [$this->with(['approve' => 1], 'b@test.local'), $this->with(['approve' => 1], 'c@test.local')];
        $b->forceFill(['made_by' => $this->admin->id])->saveQuietly();

        // كما هو اليوم ما لم يُطلب: من فتح حساباتِ الموظفين يحسم طلباتهم
        $this->answers($this->admin, $this->request($b))->assertRedirect();

        $this->hubSetting('approval.makers_apart', '1');
        $this->answers($this->admin, $this->request($b))->assertForbidden();
        $this->answers($b, $this->request($this->admin))->assertForbidden();
        $this->answers($c, $this->request($b))->assertRedirect();
        $this->answers($this->owner, $this->request($b))->assertRedirect();

        // ومن فتح مالكُ النظام حسابَه شخصٌ ثانٍ
        $b->forceFill(['made_by' => $this->owner->id])->saveQuietly();
        $this->answers($b, $this->request($this->owner))->assertRedirect();
    }

    // ── العودةُ من نسخة ──

    public function test_a_restored_backup_still_says_who_knows_it(): void
    {
        $u = $this->gives($this->employee, $this->admin);
        $u->forceFill(['made_by' => $this->owner->id])->saveQuietly();
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        DB::table('users')->where('id', $u->id)->update(['password_set_by' => null, 'made_by' => null]);
        $this->artisan('hub:import', ['file' => $files[0]])->assertExitCode(0);
        @unlink($files[0]);

        $this->assertSame([(string) $this->admin->id, (string) $this->owner->id], [$u->refresh()->password_set_by, $u->made_by]);
    }
}
