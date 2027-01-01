<?php

namespace Tests\Feature\Review32;

use App\Models\Company;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyAuthority;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\Recovery\Recoveries;
use App\Support\Access\Recovery\RecoveryTerms;
use App\Support\Security\StepUp;
use App\Support\Security\Totp;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ لدفعة الوصول: من يسترد وحدَه، وما يعود بنفسه، وما يُجمع لمن لا يجمع */
class AccessReviewTest extends TestCase
{
    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-01 09:00:00');
        $this->seedCore();
        config(['mail.default' => 'smtp']);
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    /** @param array<string, int> $flags @param array<string, array<string, int>> $matrix @param list<Company>|null $companies */
    private function person(string $mail, array $flags = [], array $matrix = ['fin' => ['v' => 1]], ?array $companies = null): User
    {
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => $companies === null ? [] : array_map(fn ($c) => $c->id, $companies), 'company_reach' => $companies === null ? 'all' : 'listed']);
    }

    private function as(User $u): static
    {
        $this->flushSession();

        return $this->actingAs($u)->identityConfirmed();
    }

    // مديرٌ واحدٌ يفتح حساباً ثانياً ويبدّل كلمتَه من داخله، فيوافق به على ما فتحه هو. والإعدادُ الذي يمنعه مطفأٌ افتراضاً
    public function test_one_admin_with_a_second_account_of_their_own_is_not_two_people(): void
    {
        $this->hubSetting(RecoveryTerms::KEY, '1');
        $one = $this->person('one@test.local', ['users' => 1]);
        $this->person('other@test.local', ['users' => 1]);   // ثانٍ حقيقيٌّ لا يُسأل
        $lost = $this->person('lost@test.local', ['users' => 1]);
        $lost->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => Totp::secret()])->saveQuietly();

        $this->as($one)->post(route('users.store'), ['name' => 'ظلّه', 'email' => 'shadow@test.local', 'role_id' => $one->role_id, 'status' => 'نشط',
            'password' => 'Str0ng!Pass2026', 'company_reach' => 'all'])->assertSessionHasNoErrors();
        $shadow = User::where('email', 'shadow@test.local')->sole();
        $this->assertSame($one->id, $shadow->made_by);
        $this->as($shadow)->put(route('profile.password'), ['current' => 'Str0ng!Pass2026', 'password' => 'Again!Pass2026', 'password_confirmation' => 'Again!Pass2026'])->assertSessionHasNoErrors();
        $this->assertNull($shadow->fresh()->password_set_by);

        $this->as($one)->post(route('users.recovery.open', $lost), ['reason' => 'ضاع هاتفه أمس في السفر', 'checked' => 'كلّمته على رقمه المعروف']);
        $r = Recoveries::live($lost->fresh());
        $this->assertNotNull($r);
        $this->as($shadow->fresh())->post(route('users.recovery.approve', [$lost->id, $r->id]), ['seen' => $r->seen()]);
        $this->assertSame('waiting', $r->fresh()->state, 'من فتح الاستردادَ وافق عليه بحسابه الثاني');
    }

    // جلسةُ مالكٍ تُركت مفتوحةً تطفئ شرطَ الشخصين بلا تأكيد هوية، فيعود مديرٌ واحدٌ يفكّ الخطوتين وحدَه
    public function test_turning_the_two_person_rule_off_asks_who_you_are(): void
    {
        $this->hubSetting(RecoveryTerms::KEY, '1');
        $this->flushSession();
        $this->actingAs($this->owner)->post(route('settings.update'), ['security_recovery_two__sent' => '1']);
        $this->assertSame('1', (string) setting(RecoveryTerms::KEY), 'أُطفئ بلا تأكيد هوية');
    }

    // فعلٌ في شركةٍ أُغلقت عن صاحبه بموعدها يعود يومَ تُفتح له ثانيةً، والسحبُ اليدويُّ يُنهيه
    public function test_an_act_does_not_come_back_with_a_company_whose_date_had_passed(): void
    {
        $admin = $this->person('admin@test.local', ['users' => 1], ['fin' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]]);
        $kid = $this->person('kid@test.local', [], ['fin' => ['v' => 1]], [$this->a]);
        $open = fn (int $days) => CompanyGrantDesk::give($admin, $kid, [$this->b->id], null, now()->addDays($days), 'يغطّي زميلاً غائباً');
        $this->assertNull($open(3));
        StepUp::stamp();
        $this->assertNull(CompanyGrantDesk::allow($admin, $kid, $this->b->id, 'fin', ['e'], now()->addDays(3), 'يغطّي زميلاً غائباً'));
        // تقصيرُ مدّة الشركة لا يُقصّر الفعل
        $this->assertNull($open(1));
        $this->travel(2)->days();
        $this->assertSame([], CompanyAuthority::companies($kid->fresh(), 'fin', 'e'));
        $this->assertNull($open(5));
        $this->assertSame([], CompanyAuthority::companies($kid->fresh(), 'fin', 'e'), 'عاد التعديلُ مع الشركة ولم يمنحه أحدٌ ثانيةً');
    }

    // وتضييقُ من يرى الكلَّ بمنحةٍ يغلق شركةً له فيها فعلٌ دائم، فيعود الفعلُ حين تُفتح
    public function test_an_act_ends_when_a_grant_narrows_the_account(): void
    {
        $admin = $this->person('admin@test.local', ['users' => 1], ['fin' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]]);
        $kid = $this->person('kid@test.local');
        StepUp::stamp();
        $this->assertNull(CompanyGrantDesk::allow($admin, $kid, $this->b->id, 'fin', ['e'], null, 'محاسبُ الشركة الثانية'));
        $this->assertNull(CompanyGrantDesk::give($admin, $kid, [$this->a->id], null, now()->addDays(3), 'صار لشركةٍ واحدة', true));
        $this->assertSame([], CompanyAuthority::companies($kid->fresh(), 'fin', 'e'));
        $this->assertNotNull(UserCompanyPermission::sole()->revoked_at, 'بقي الفعلُ نائماً في شركةٍ أُغلقت عنه');
    }

    // «بوابتي» بلا شركةٍ مختارة تعرض ما ينتظره من الشركتين معاً، وشارتُها تجمعهما
    public function test_the_portal_does_not_combine_for_who_may_not(): void
    {
        $one = $this->person('one@test.local', ['combine' => 0], ['tasks' => ['v' => 1]], [$this->a, $this->b]);
        foreach ([[$this->a, 'مهمة النخيل'], [$this->b, 'مهمة الصفصاف']] as [$c, $t]) {
            Task::create(['title' => $t, 'company_id' => $c->id, 'assignee_id' => $one->id, 'status' => 'جديدة', 'due' => '2026-05-20']);
        }
        $this->actingAs($one)->withSession(['hub.company' => $this->a->id]);
        $this->get('/m/tasks')->assertOk()->assertSee('مهمة النخيل')->assertDontSee('مهمة الصفصاف');
        $this->get(route('portal.me'))->assertOk()->assertSee('مهمة النخيل')->assertDontSee('مهمة الصفصاف');
    }
}
