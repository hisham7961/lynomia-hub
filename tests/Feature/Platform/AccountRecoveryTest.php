<?php

namespace Tests\Feature\Platform;

use App\Models\AccountRecovery;
use App\Models\OutboxMessage;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\Recovery\Recoveries;
use App\Support\Access\Recovery\RecoveryTerms;
use App\Support\Platform\SchemaCache;
use App\Support\Security\SecurityPosture;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** D-011: لا يكتمل استردادُ حسابٍ ذي صلاحيةٍ بمن بدأه، وينتهي بمهلة، والحسابُ مغلقٌ ما دام مفتوحاً، وصاحبُه يوقفه. */
class AccountRecoveryTest extends TestCase
{
    use InteractsWithMobileAuth;

    private User $first;

    private User $second;

    private User $lost;

    private const WHY = ['reason' => 'ضاع هاتفه أمس في السفر', 'checked' => 'كلّمته على رقمه المعروف'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-01 09:00:00');
        $this->seedCore();
        config(['mail.default' => 'smtp']);
        $this->first = $this->person('first@test.local', ['users' => 1]);
        $this->second = $this->person('second@test.local', ['users' => 1]);
        $this->lost = $this->person('lost@test.local', ['users' => 1]);
        $this->lost->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => Totp::secret()])->saveQuietly();
        $this->hubSetting(RecoveryTerms::KEY, '1');
    }

    /** @param array<string, int> $flags */
    private function person(string $mail, array $flags, string $name = ''): User
    {
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => ['fin' => ['v' => 1]]]);

        return User::create(['name' => $name ?: 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'company_reach' => 'all']);
    }

    private function as(User $u): static
    {
        $this->flushSession();

        return $this->actingAs($u)->identityConfirmed();
    }

    private function open(?User $by = null, ?User $of = null): ?AccountRecovery
    {
        $this->as($by ?? $this->first)->post(route('users.recovery.open', $of ?? $this->lost), self::WHY);

        return Recoveries::live(($of ?? $this->lost)->fresh());
    }

    private function approve(User $by, AccountRecovery $r, ?string $seen = null): TestResponse
    {
        return $this->as($by)->post(route('users.recovery.approve', [$r->user_id, $r->id]), ['seen' => $seen ?? $r->seen()]);
    }

    /** الرابطُ كما وصل بريدَ صاحبه */
    private function mailed(string $what): string
    {
        $text = (string) OutboxMessage::query()->where('kind', 'account_recovery')->where('target', 'lost@test.local')->orderByDesc('created_at')->get()
            ->map(fn ($m) => (string) $m->text)->first(fn (string $t) => preg_match($what, $t) === 1);
        $this->assertSame(1, preg_match('#/recover/([A-Za-z0-9]{48})#', $text, $m));

        return $m[1];
    }

    private function guest(): static
    {
        auth()->logout();
        $this->flushSession();

        return $this;
    }

    private function login(string $password = 'Secret!2026x'): TestResponse
    {
        return $this->guest()->post(route('login'), ['email' => 'lost@test.local', 'password' => $password]);
    }

    public function test_one_person_takes_a_privileged_account_today_and_not_with_the_setting(): void
    {
        $form = ['name' => $this->lost->name, 'email' => $this->lost->email, 'role_id' => $this->lost->role_id, 'status' => 'نشط'];
        // مطفأً: كما اليوم. مديرٌ واحدٌ يفكّ الخطوتين ويضع كلمةً
        $this->hubSetting(RecoveryTerms::KEY, '0');
        $this->as($this->first)->post(route('users.twofa.off', $this->lost))->assertSessionHas('ok');
        $this->assertFalse((bool) $this->lost->fresh()->totp_enabled);
        $this->get(route('users.recovery', $this->lost))->assertNotFound();
        $this->post(route('users.recovery.open', $this->lost), self::WHY)->assertNotFound();

        $this->lost->fresh()->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => Totp::secret()])->saveQuietly();
        $this->hubSetting(RecoveryTerms::KEY, '1');
        $this->as($this->first)->post(route('users.twofa.off', $this->lost))->assertRedirect(route('users.recovery', $this->lost));
        $this->assertTrue((bool) $this->lost->fresh()->totp_enabled);
        $this->put(route('users.update', $this->lost), ['password' => 'Str0ng!Pass2026'] + $form)->assertForbidden();
        $this->put(route('users.update', $this->lost), ['email' => 'mine@test.local'] + $form)->assertForbidden();
        // ولا بإضعاف دوره في الحفظة نفسِها، ولا قبلها بيوم
        $weak = Role::create(['name' => 'ضعيف', 'scope' => 'all', 'flags' => ['combine' => 0], 'matrix' => ['fin' => ['v' => 1]]]);
        $this->put(route('users.update', $this->lost), ['password' => 'Str0ng!Pass2026', 'role_id' => $weak->id] + $form)->assertForbidden();
        $this->put(route('users.update', $this->lost), ['role_id' => $weak->id] + $form)->assertSessionHasNoErrors();
        $this->assertSame($weak->id, $this->lost->fresh()->role_id);
        $this->travel(1)->days();
        $this->as($this->first)->post(route('users.twofa.off', $this->lost))->assertRedirect(route('users.recovery', $this->lost));
        $this->put(route('users.update', $this->lost), ['password' => 'Str0ng!Pass2026', 'role_id' => $weak->id] + $form)->assertForbidden();
        $this->assertTrue(password_verify('Secret!2026x', (string) $this->lost->fresh()->password));

        // ومن لا صلاحيةَ له كما كان، وصاحبُ الحساب يبدّل كلمتَه
        $plain = $this->person('plain@test.local', []);
        $plain->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => Totp::secret()])->saveQuietly();
        $this->as($this->first)->post(route('users.twofa.off', $plain))->assertSessionHas('ok');
        $this->assertFalse((bool) $plain->fresh()->totp_enabled);
        $this->actingAs($this->second);
        $this->second->choosePassword('Another!Pass2026', true)->save();
        $this->assertTrue(password_verify('Another!Pass2026', (string) $this->second->fresh()->password));
    }

    public function test_two_people_a_delay_and_a_new_second_step(): void
    {
        $r = $this->open();
        $this->assertNotNull($r);
        $this->assertSame(AccountRecovery::WAITING, $r->state);
        // مغلقٌ ما دام مفتوحاً، على الويب والجوال
        $this->login()->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->mobileLoginRequest('lost@test.local')->assertForbidden();
        $this->assertDatabaseHas('notifications_hub', ['user_id' => $this->lost->id, 'kind' => 'security']);
        $this->assertDatabaseHas('notifications_hub', ['user_id' => $this->second->id, 'record_id' => $this->lost->id]);

        // من بدأه لا يكمله
        $this->approve($this->first, $r)->assertSessionHas('err');
        $this->assertSame(AccountRecovery::WAITING, $r->fresh()->state);
        $this->assertDatabaseHas('audits', ['action' => Recoveries::TURNED_AWAY, 'record_id' => $this->lost->id, 'user_id' => $this->first->id]);

        $this->as($this->second)->get(route('users.recovery', $this->lost))->assertOk()->assertSee(self::WHY['reason'])->assertSee(self::WHY['checked'])->assertSee($r->seen());
        $page = $this->approve($this->second, $r)->assertSessionHas('ok');
        $link = $this->mailed('/رابطُ استرداد/u');
        // ولا يراه من فتح ولا من وافق، ولا يُحفظ صريحاً
        $this->assertStringNotContainsString($link, (string) $page->getContent() . $this->get(route('users.recovery', $this->lost))->getContent());
        $this->assertStringNotContainsString($link, (string) json_encode(DB::table('account_recoveries')->get()) . json_encode(DB::table('audits')->get()));

        // قبل ساعتين لا يعمل
        $this->guest()->get(route('recover.show', $link))->assertOk()->assertSee('2026-06-01 11:00')->assertDontSee('name="code"', false);
        $this->post(route('recover.finish', $link), ['password' => 'Secret!2026x', 'code' => '000000'])->assertSessionHasErrors('code');
        $this->travel(121)->minutes();
        $this->get(route('recover.show', $link))->assertOk()->assertSee('name="code"', false)->assertHeader('Cache-Control');
        $secret = (string) $r->fresh()->secret;
        $this->assertNotSame($secret, DB::table('account_recoveries')->value('secret'));

        // كلمةٌ خاطئة، ثم رمزٌ خاطئ، ثم الصحيحان: لا يُدخله
        $this->post(route('recover.finish', $link), ['password' => 'wrong', 'code' => Totp::code($secret)])->assertSessionHasErrors('code');
        $this->assertTrue($this->lost->fresh()->isRecovering());
        $this->post(route('recover.finish', $link), ['password' => 'Secret!2026x', 'code' => Totp::code($secret)])->assertRedirect(route('login'));
        $this->assertGuest();
        $u = $this->lost->fresh();
        $this->assertSame([true, $secret, false], [(bool) $u->totp_enabled, (string) $u->totp_secret_cipher, $u->isRecovering()]);
        $this->assertNull(DB::table('account_recoveries')->value('secret'));
        // ومرّةً واحدة
        $this->get(route('recover.show', $link))->assertStatus(410);
        $this->login()->assertRedirect(route('login.otp'));
    }

    public function test_two_accounts_of_one_hand_are_not_two_people(): void
    {
        // الثاني كلمتُه وضعها الأوّل
        $this->second->forceFill(['password_set_by' => $this->first->id])->saveQuietly();
        $r = $this->open();
        $this->assertNotNull($r, 'المالكُ يصلح ثانياً');
        $this->approve($this->second, $r)->assertSessionHas('err', Recoveries::REASONS['same_as_opener']);
        // ومن وضع كلمةَ صاحب الحساب لا يوافق
        $third = $this->person('third@test.local', ['users' => 1]);
        $third->forceFill(['password_set_by' => null, 'made_by' => null])->saveQuietly();   // ثالثٌ حقيقيّ لم يفتح حسابَه أحدُهما
        $this->lost->forceFill(['password_set_by' => $third->id])->saveQuietly();
        $this->approve($third, $r)->assertSessionHas('err', Recoveries::REASONS['one_hand']);
        $this->assertSame(AccountRecovery::WAITING, $r->fresh()->state);
        // ولا صاحبُ الحساب نفسُه، ومن فتحه ثم نُزع حقُّه لا يُبنى عليه
        $this->first->role->update(['flags' => []]);
        $this->approve($this->owner, $r)->assertSessionHas('err', Recoveries::REASONS['opener_gone']);
        $this->as($this->owner)->post(route('users.recovery.end', [$this->lost, $r]), ['why' => 'لم يطلبه'])->assertSessionHas('ok');
        $this->assertFalse($this->lost->fresh()->isRecovering());
        // ومن كتب بريدَه لا يفتحه
        $this->lost->forceFill(['password_set_by' => null, 'email_set_by' => $third->id, 'email_settled_at' => null])->saveQuietly();
        $this->assertNull($this->open($third));
        $this->assertFalse($this->lost->fresh()->isRecovering());
    }

    /** من فتح الحسابين واحدٌ ولو بينهما حساب، والإعدادُ مطفأ. ومن فتحهما مالكُ النظام شخصان */
    public function test_who_made_both_accounts_is_one_person_whatever_the_setting(): void
    {
        $this->assertSame('0', (string) setting('approval.makers_apart', '0'));
        $r = $this->open();
        foreach ([[$this->first->id, null], [null, $this->second->id]] as [$second, $first]) {
            $this->second->forceFill(['made_by' => $second])->saveQuietly();
            $this->first->forceFill(['made_by' => $first])->saveQuietly();
            $this->approve($this->second, $r)->assertSessionHas('err', Recoveries::REASONS['same_as_opener']);
        }
        // شخصٌ ثالثٌ فتح الأوّل، وفتح من فتح الثاني
        $boss = $this->person('boss@test.local', []);
        $shadow = $this->person('shadow@test.local', []);
        $shadow->forceFill(['made_by' => $boss->id, 'password_set_by' => null])->saveQuietly();
        $this->first->forceFill(['made_by' => $boss->id])->saveQuietly();
        $this->second->forceFill(['made_by' => $shadow->id])->saveQuietly();
        $this->approve($this->second, $r)->assertSessionHas('err', Recoveries::REASONS['same_as_opener']);
        $this->assertSame(AccountRecovery::WAITING, $r->fresh()->state);

        foreach ([$this->first, $this->second] as $u) $u->forceFill(['made_by' => $this->owner->id])->saveQuietly();
        $this->approve($this->second, $r)->assertSessionHas('ok');
        $this->assertSame(AccountRecovery::APPROVED, $r->fresh()->state);
    }

    public function test_the_one_who_agrees_agrees_to_what_was_on_the_screen(): void
    {
        $r = $this->open();
        $seen = $r->seen();
        DB::table('account_recoveries')->where('id', $r->id)->update(['checked' => 'شيءٌ آخر كُتب بعدها']);
        $this->approve($this->second, $r, $seen)->assertSessionHas('err', Recoveries::REASONS['changed']);
        // وبريدٌ تبدّل بعد الفتح لا يصله الرابط
        DB::table('users')->where('id', $this->lost->id)->update(['email' => 'else@test.local']);
        $this->approve($this->second, $r = $r->fresh())->assertSessionHas('err', Recoveries::REASONS['changed']);
        $this->assertSame(1, OutboxMessage::query()->where('kind', 'account_recovery')->count());
    }

    public function test_the_person_stops_it_and_it_ends_by_itself(): void
    {
        $r = $this->open();
        $stop = $this->mailed('/فُتح في/u');
        // ورابطُ الإيقاف لا يفتح شيئاً
        $this->guest()->get(route('recover.show', $stop))->assertStatus(410);
        $this->get(route('recover.stop', $stop))->assertOk();
        $this->assertTrue($r->fresh()->isLive(), 'فتحُ الصفحة وحدَه لا يوقف');
        $this->post(route('recover.stop.do', $stop))->assertRedirect(route('login'));
        $this->assertSame(AccountRecovery::STOPPED, $r->fresh()->state);
        $this->approve($this->second, $r->fresh())->assertSessionHas('err', Recoveries::REASONS['over']);
        $this->login()->assertRedirect(route('login.otp'));   // كما كان، وبهاتفه القديم

        // بلا جوابٍ ينتهي بيوم
        $r = $this->open();
        $this->assertNull(Recoveries::cannotApprove($this->second, $r));
        $this->travel(25)->hours();
        $this->assertFalse($this->lost->fresh()->isRecovering());
        $this->approve($this->second, $r)->assertSessionHas('err', Recoveries::REASONS['over']);
        $this->login()->assertRedirect(route('login.otp'));

        // والرابطُ بعد يومٍ من عمله، وبعد خمس محاولات
        $r = $this->open();
        $this->approve($this->second, $r);
        $link = $this->mailed('/رابطُ استرداد/u');
        $this->travel(27)->hours();
        $this->guest()->get(route('recover.show', $link))->assertStatus(410);
        $r = $this->open();
        $this->approve($this->second, $r);
        $link = $this->mailed('/رابطُ استرداد/u');
        $this->travel(3)->hours();
        $this->guest()->get(route('recover.show', $link))->assertOk();
        for ($i = 0; $i < RecoveryTerms::TRIES; $i++) $this->post(route('recover.finish', $link), ['password' => 'Secret!2026x', 'code' => '000000'])->assertSessionHasErrors();
        $this->assertSame(AccountRecovery::STOPPED, $r->fresh()->state);
        $this->get(route('recover.show', $link))->assertStatus(410);
    }

    public function test_every_door_asks_the_right_then_who_you_are(): void
    {
        $plain = $this->person('plain@test.local', []);
        $r = $this->open();
        foreach ([$plain, $this->viewer] as $who) {
            $this->as($who)->get(route('users.recovery', $this->lost))->assertForbidden();
            $this->post(route('users.recovery.open', $this->lost), self::WHY)->assertForbidden();
            $this->post(route('users.recovery.approve', [$this->lost, $r]), ['seen' => $r->seen()])->assertForbidden();
            $this->post(route('users.recovery.end', [$this->lost, $r]), ['why' => 'سبب'])->assertForbidden();
        }
        // حسابُ المالك لا يفتحه إلا مالك
        $this->as($this->first)->post(route('users.recovery.open', $this->owner), self::WHY)->assertForbidden();
        // بلا تأكيد هويّة لا يُكتب شيء
        $this->flushSession()->actingAs($this->second)->post(route('users.recovery.approve', [$this->lost, $r]), ['seen' => $r->seen()])->assertRedirect();
        $this->assertSame(AccountRecovery::WAITING, $r->fresh()->state);
        // والبريدُ المحجوبُ عن دوره محجوبٌ هنا
        $this->as($this->second)->get(route('users.recovery', $this->lost))->assertOk()->assertSee('lost@test.local</bdi>', false);
        $this->second->role->update(['field_rules' => ['users' => ['email' => 'hide']]]);
        $this->as($this->second->fresh())->get(route('users.recovery', $this->lost))->assertOk()->assertDontSee('lost@test.local</bdi>', false);
        // ومديرُ شركةٍ أخرى لا يراه
        $a = \App\Models\Company::create(['name_ar' => 'الأولى', 'status' => 'نشطة']);
        $b = \App\Models\Company::create(['name_ar' => 'الثانية', 'status' => 'نشطة']);
        $far = $this->person('far@test.local', ['users' => 1]);
        $far->update(['companies' => [$b->id]]);
        DB::table('users')->where('id', $this->lost->id)->update(['companies' => json_encode([$a->id]), 'company_reach' => 'listed']);
        $this->as($far)->get(route('users.recovery', $this->lost))->assertForbidden();
        $this->post(route('users.recovery.approve', [$this->lost, $r]), ['seen' => $r->seen()])->assertForbidden();
    }

    public function test_no_second_person_or_no_mail_is_said_before_the_account_is_shut(): void
    {
        config(['mail.default' => 'log']);
        $this->assertNull($this->open());
        config(['mail.default' => 'smtp']);
        foreach ([$this->second, $this->owner] as $u) $u->forceFill(['status' => User::STATUS_SUSPENDED])->saveQuietly();
        $this->assertNull($this->open());
        $this->get(route('users.recovery', $this->lost))->assertOk()->assertSee(Recoveries::REASONS['nobody_second'])->assertDontSee('name="reason"', false);
        $this->assertFalse($this->lost->fresh()->isRecovering());
        $this->assertSame(2, DB::table('audits')->where('action', Recoveries::TURNED_AWAY)->count());
    }

    public function test_the_only_owner_is_let_back_in_from_the_server(): void
    {
        $this->hubSetting(RecoveryTerms::KEY, '0');   // طريقُ الخادم لا يتبع الإعداد
        $o = $this->owner;
        $run = fn (string $mail, string $why, array $x = []) => Artisan::call('hub:recover-owner', ['email' => $mail, '--reason' => $why] + $x);
        $this->assertSame(1, $run($o->email, 'ضاع هاتفه في السفر'), 'بلا خطوتين لا شيءَ يُسترد');
        $o->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => Totp::secret()])->saveQuietly();
        $this->assertSame(1, $run($o->email, 'قصير'));
        $this->assertSame(1, $run('first@test.local', 'ضاع هاتفه في السفر'), 'لغير المالك صفحتُه');
        $this->assertSame(0, $run($o->email, 'ضاع هاتفه في السفر'));
        $this->assertStringNotContainsString('/recover/', Artisan::output());
        $this->assertTrue($o->fresh()->isRecovering());
        $this->assertDatabaseHas('audits', ['action' => Recoveries::FROM_SERVER, 'record_id' => $o->id]);
        $this->assertDatabaseHas('notifications_hub', ['user_id' => $this->first->id, 'record_id' => $o->id]);
        // ويُعاد فيحلّ محلَّه، والرابطُ يُطبع لمن طلبه
        $this->assertSame(0, $run($o->email, 'ضاع هاتفه في السفر', ['--show' => true]));
        $this->assertSame(1, preg_match('#/recover/([A-Za-z0-9]{48})#', Artisan::output(), $m));
        $this->assertSame(1, AccountRecovery::live('user_id', (string) $o->id)->count());
        $this->travel(3)->hours();
        $this->guest()->get(route('recover.show', $m[1]))->assertOk()->assertSee('name="code"', false);

        $other = User::create(['name' => 'مالكٌ ثانٍ', 'email' => 'o2@test.local', 'password' => 'Secret!2026x', 'role_id' => $o->role_id, 'status' => 'نشط']);
        $this->assertSame(1, $run($o->email, 'ضاع هاتفه في السفر'), 'له مالكٌ آخر يفتحه');
        $this->assertNotNull($other->id);
    }

    /** مالكان ضاع أحدُهما والإعدادُ مفعَّل: الآخر لا يجد من يوافقه، فطريقُه من الخادم. ولا يصنعه أحدٌ من الموقع وحدَه */
    public function test_one_of_two_owners_is_let_back_in_from_the_server_with_the_protection_on(): void
    {
        config(['mail.default' => 'smtp']);
        $lost = $this->owner;
        $lost->forceFill(['totp_enabled' => true, 'totp_secret_cipher' => Totp::secret()])->saveQuietly();
        $owner = fn (string $n) => User::create(['name' => $n, 'email' => $n . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $lost->role_id, 'status' => 'نشط']);
        $other = $owner('o2');
        $this->assertTrue(RecoveryTerms::on());
        $this->assertSame('nobody_second', Recoveries::cannotOpen($other, $lost->fresh()));
        $this->as($other)->identityConfirmed()->post(route('users.twofa.off', $lost));
        $this->assertTrue((bool) $lost->fresh()->totp_enabled);
        $this->as($other)->get(route('users.recovery', $lost))->assertOk()->assertSee('دليل التشغيل، البند 19');

        $run = fn () => Artisan::call('hub:recover-owner', ['email' => $lost->email, '--reason' => 'ضاع هاتفه في السفر']);
        auth()->logout();
        $this->assertSame(0, $run(), Artisan::output());
        $this->assertTrue($lost->fresh()->isRecovering());
        $this->assertTrue(RecoveryTerms::on());
        $this->assertDatabaseHas('audits', ['action' => Recoveries::FROM_SERVER, 'record_id' => $lost->id]);
        $this->assertDatabaseHas('notifications_hub', ['user_id' => $other->id, 'record_id' => $lost->id]);

        // وبثالثٍ يصلح للموافقة يُردّ الأمرُ ويُسمّى من يستردّه
        $owner('o3');
        $this->assertSame(1, $run());
        $this->assertStringContainsString('من صفحة الحساب', Artisan::output());
        // ولا يصلح الثالثُ إن انقطع البريد: الطريقُ من الخادم وحدَه
        config(['mail.default' => 'log']);
        $this->assertSame(0, $run());
    }

    public function test_the_code_before_its_migration_and_the_suggestion(): void
    {
        $this->hubSetting(RecoveryTerms::KEY, '0');
        $row = collect(SecurityPosture::checks())->firstWhere('key', 'recovery_two');
        $this->assertSame('wn', $row['tone']);
        $this->hubSetting(RecoveryTerms::KEY, '1');
        $this->assertSame('ok', collect(SecurityPosture::checks())->firstWhere('key', 'recovery_two')['tone']);

        $m = require database_path('migrations/2027_01_08_000204_create_account_recoveries_table.php');
        $m->down();
        SchemaCache::flush();
        $this->assertFalse(RecoveryTerms::on());
        $this->as($this->first)->post(route('users.twofa.off', $this->lost))->assertSessionHas('ok');
        $this->login()->assertRedirect();
        $this->guest()->get(route('recover.show', str_repeat('a', 48)))->assertStatus(410);
        $m->up();
        SchemaCache::flush();
    }
}
