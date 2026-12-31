<?php

namespace Tests\Feature\Platform;

use App\Http\Controllers\Api\MobileContextController;
use App\Models\Client;
use App\Models\Company;
use App\Models\HubNotification;
use App\Models\Role;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\CompanyGrants;
use Illuminate\Support\Carbon;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** بدايةُ المنحة ونهايتُها لحسابٍ كان يرى الكلّ: لا تحجب قبل بدايتها، ولا تفتح بعد نهايتها، ويُقال ما سيحدث ومتى */
class CompanyGrantStartTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const WHY = 'يغطّي زميلاً في إجازته';

    private Company $a;

    private Company $b;

    private Client $inA;

    private User $admin;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        $this->inA = Client::create(['name' => 'عميل النخيل', 'company_id' => $this->a->id]);
        Client::create(['name' => 'عميل الصفصاف', 'company_id' => $this->b->id]);
        $this->admin = $this->person('admin@test.local', ['users' => 1]);
        $this->u = $this->person('dated@test.local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $mail, array $flags = [], array $companies = []): User
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $all]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies ?: null]);
    }

    /** من بابه: نموذجُ المنح في صفحة الحساب */
    private function give(string $from, string $to, array $more = ['narrow' => 1], ?User $u = null)
    {
        return $this->actingAs($this->admin)->post(route('users.grants.store', $u ?? $this->u),
            ['company_ids' => [$this->b->id], 'starts_on' => $from, 'ends_on' => $to, 'reason' => self::WHY] + $more);
    }

    /** @return list<string>|null ما يراه وقد مضى الوقت */
    private function sees(?string $at = null): ?array
    {
        if ($at) Carbon::setTestNow($at);
        CompanyGrants::forget();

        return hub_company_ids($this->u->fresh());
    }

    private function phoneContext(User $u): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u, 'inst-start-' . substr(md5($u->id . now()), 0, 8))['access_token']))->getJson('/api/mobile/v1/context')->assertOk();
    }

    public function test_a_grant_takes_nothing_away_before_it_begins(): void
    {
        $this->give('2027-02-04', '2027-02-09', [])->assertSessionHasErrors('narrow', null, 'grants');
        $this->give('2027-02-04', '2027-02-09')->assertSessionHasNoErrors()->assertSessionHas('ok', 'حُفظت المنحة، وتُفتح الشركة يوم 2027-02-04');

        $this->assertNull($this->sees(), 'منحةٌ تبدأ بعد ثلاثة أيام أغلقت كلَّ شيءٍ من اليوم');
        $this->actingAs($this->u->fresh())->get('/m/clients')->assertOk()->assertSee('عميل النخيل')->assertSee('عميل الصفصاف')->assertDontSee('لا شركة في نطاقك الآن');
        $this->phoneContext($this->u)->assertJsonPath('data.company_notice', null)->assertJsonPath('data.companies.count', 2);
        $this->assertNull($this->sees('2027-02-03 23:59:59'));

        // ثم تبدأ وتنتهي في موعدها
        $this->assertSame([$this->b->id], $this->sees('2027-02-04 00:00:00'));
        $this->actingAs($this->u->fresh())->get('/m/clients')->assertOk()->assertDontSee('عميل النخيل')->assertSee('عميل الصفصاف');
        $this->assertSame([$this->b->id], $this->sees('2027-02-09 23:59:59'));
        $this->assertSame([], $this->sees('2027-02-10 00:00:00'), 'انتهاءُ المنحة لا يعيده يرى الكلّ');
        $this->actingAs($this->u->fresh())->get('/m/clients')->assertOk()->assertSee('انتهت مدةُ ما مُنح لك أو سُحب');
    }

    /** ومن بدأ الدقيقةَ نفسَها في عمليةٍ لم تُعد القراءة: البدايةُ تُقرأ عند السؤال */
    public function test_the_beginning_is_read_when_asked_not_when_loaded(): void
    {
        $this->give('2027-02-04', '2027-02-09');
        Carbon::setTestNow('2027-02-03 23:59:40');
        CompanyGrants::forget();
        $u = $this->u->fresh();
        $this->assertNull(hub_company_ids($u));
        Carbon::setTestNow('2027-02-04 00:00:05');
        $this->assertSame([$this->b->id], hub_company_ids($u));
    }

    public function test_the_page_says_what_will_happen_and_when(): void
    {
        $page = fn () => preg_replace('/\s+/u', ' ', strip_tags((string) $this->actingAs($this->admin)->get(route('users.edit', $this->u))->assertOk()->getContent()));
        $before = $page();
        $this->assertStringContainsString('من بداية المنحة (اليومُ المكتوب في «من يوم»، أو الآن إن تُرك فارغاً) لا يرى إلا ما مُنح له، وبعد نهايتها لا يرى أيَّ شركة', $before);
        $this->assertStringNotContainsString('إلى أن تبدأ منحتُه', $before);

        $this->give('2027-02-04', '2027-02-09');
        $this->assertStringContainsString('يرى هذا الحساب كلَّ الشركات إلى أن تبدأ منحتُه يوم 2027-02-04. ومن ذلك اليوم لا يرى إلا ما مُنح له', $page());
        $said = (string) HubNotification::where('user_id', $this->u->id)->where('kind', 'security')->orderByDesc('id')->value('text');
        $this->assertStringContainsString('تُفتح لك «شركة الصفصاف» من 2027-02-04 حتى 2027-02-09. ومن ذلك اليوم لا ترى إلا ما مُنح لك.', $said);

        Carbon::setTestNow('2027-02-05 10:00:00');
        $this->assertStringNotContainsString('إلى أن تبدأ منحتُه', $page());
        Carbon::setTestNow('2027-02-12 10:00:00');
        $this->assertStringContainsString('لا يرى هذا الحساب أيَّ شركة الآن، ولا قائمةَ دائمةً له: انتهت منحُه أو سُحبت.', $page());
    }

    public function test_a_grant_cancelled_before_it_begins_never_limited_anyone(): void
    {
        $this->give('2027-02-04', '2027-02-09');
        $g = UserCompanyGrant::where('user_id', $this->u->id)->orderBy('id')->firstOrFail();
        $this->actingAs($this->admin)->post(route('users.grants.takeback', [$this->u, $g->id]), ['take_back_reason' => 'عاد الزميل'])
            ->assertSessionHas('ok', 'أُلغيت المنحة قبل أن تبدأ');
        $this->assertStringContainsString('أُلغي فتحُ «شركة الصفصاف» لك، وكان من 2027-02-04', (string) HubNotification::where('user_id', $this->u->id)->orderByDesc('created_at')->orderByDesc('id')->pluck('text')->implode(' | '));
        foreach ([null, '2027-02-05 10:00:00', '2027-03-01 10:00:00'] as $at) $this->assertNull($this->sees($at), 'منحةٌ أُلغيت قبل أن تبدأ أغلقت الشركاتِ في يومها');
        $this->assertSame('not_limited', CompanyGrantDesk::lift($this->admin, $this->u, 'لا قيدَ ليُرفع عنه'));

        // وما سُحب بعد أن بدأ يُبقيه مقيَّداً كما كان
        $this->give('2027-03-01', '2027-03-09');
        $this->assertSame([$this->b->id], $this->sees());
        $g = UserCompanyGrant::where('user_id', $this->u->id)->whereNull('revoked_at')->orderBy('id')->firstOrFail();
        $this->assertNull(CompanyGrantDesk::takeBack($this->admin, $g, 'عاد الزميل'));
        $this->assertSame([], $this->sees('2027-03-02 10:00:00'));
    }

    /** أُغلق عنه ما مضى وله منحةٌ قادمة: يُقال متى تُفتح، ولا يُقال «انتهت» وحدَها */
    public function test_who_is_shut_out_until_a_day_is_told_the_day(): void
    {
        $this->give('2027-02-01', '2027-02-02');
        Carbon::setTestNow('2027-02-05 10:00:00');
        $this->give('2027-02-08', '2027-02-09')->assertSessionHasNoErrors();
        $this->assertSame([], $this->sees());
        $say = 'لا شركة في نطاقك الآن. تُفتح لك شركةٌ يوم 2027-02-08.';
        $this->actingAs($this->u->fresh())->get(route('portal.me'))->assertOk()->assertSee($say)->assertDontSee('انتهت مدةُ');
        $this->phoneContext($this->u)->assertJsonPath('data.company_notice', $say)->assertJsonPath('data.companies.count', 0);
        $this->assertStringContainsString('تبدأ منحتُه القادمة يوم 2027-02-08', strip_tags((string) $this->actingAs($this->admin)->get(route('users.edit', $this->u))->getContent()));
        // ومن حاول الكتابةَ يُردّ بالجملة نفسِها
        $this->actingAs($this->u->fresh())->postJson('/comments', ['module' => 'feed', 'body' => 'منشورٌ بلا شركة'])->assertForbidden()->assertJsonPath('message', $say);
    }

    /** الجوالُ يعيد مزامنتَه كاملةً حين يتغيّر `sync_version`: عند البداية، وعند النهاية، وعند رفع القيد. ولمن لا منحةَ له كما هي */
    public function test_the_phone_starts_over_when_what_is_theirs_changes(): void
    {
        $version = function (User $u): string {
            CompanyGrants::forget();

            return (string) $this->withHeaders($this->bearer($this->mobileLogin($u, 'inst-ver-' . substr(md5($u->id . now()), 0, 8))['access_token']))
                ->getJson('/api/mobile/v1/sync/clients')->assertOk()->json('data.sync_version');
        };
        $plain = MobileContextController::schemaVersion();
        $limited = $this->person('limited@test.local', [], [$this->a->id]);
        $this->assertSame([$plain, $plain, $plain], [$version($this->owner), $version($limited), $version($this->u)], 'من لا منحةَ له لا يعيد جوالُه شيئاً');

        $this->give('2027-02-04', '2027-02-09');
        $this->assertSame($plain, $version($this->u), 'ولم تبدأ بعد');
        Carbon::setTestNow('2027-02-04 09:00:00');
        $open = $version($this->u);
        $this->assertNotSame($plain, $open);
        Carbon::setTestNow('2027-02-06 09:00:00');
        $this->assertSame($open, $version($this->u), 'لم يتغيّر شيءٌ فلا تُعاد المزامنة');
        Carbon::setTestNow('2027-02-10 09:00:00');
        $shut = $version($this->u);
        $this->assertNotContains($shut, [$open, $plain], 'انتهت منحتُه ولم يُقل لجواله أن يمحو ما زامنه');
        $this->assertSame([$plain, $plain], [$version($this->owner), $version($limited)]);

        $this->assertNull(CompanyGrantDesk::lift($this->admin, $this->u, 'عُيّن على المجموعة كلِّها'));
        $this->assertSame($plain, $version($this->u));
    }

    // ── ما يحفظه مديرُ مستخدمين مقيَّد (العيبُ الأول) ──

    private function save(User $by, User $u, array $more = [])
    {
        return $this->actingAs($by)->put(route('users.update', $u), $more + ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'status' => 'نشط', 'phone' => '55512345'])
            ->assertSessionHasNoErrors();
    }

    /** والمديرُ المقيَّدُ لا يعدّل إلا من تجمعه به شركةٌ الآن */
    public function test_saving_a_phone_number_gives_a_dated_account_nothing_for_good(): void
    {
        $half = $this->person('half@test.local', ['users' => 1], [$this->a->id, $this->b->id]);
        $this->give('2027-02-01', '2027-02-03');

        Carbon::setTestNow('2027-02-02 10:00:00');
        $this->save($half, $this->u);
        $this->assertSame(['55512345', []], [$this->u->fresh()->phone, (array) $this->u->fresh()->companies]);
        $this->assertSame([$this->b->id], $this->sees(), 'حفظُ الهاتف أعطاه شركاتِ المدير على الدوام');
        // ولا بقائمةٍ يرسلها: حسابٌ لا قائمةَ دائمةً له قيدُه للمالك
        $this->save($half, $this->u, ['companies' => [$this->a->id, $this->b->id]]);
        $this->assertSame([[], [$this->b->id]], [(array) $this->u->fresh()->companies, $this->sees()]);

        // وقد انتهت منحتُه: لا شركةَ تجمعهما
        Carbon::setTestNow('2027-02-08 10:00:00');
        CompanyGrants::forget();
        $this->actingAs($half->fresh())->put(route('users.update', $this->u), ['name' => 'آخر', 'email' => $this->u->email, 'role_id' => $this->u->role_id, 'status' => 'نشط', 'phone' => '9'])->assertForbidden();
        $this->assertSame(['55512345', [], []], [$this->u->fresh()->phone, (array) $this->u->fresh()->companies, $this->sees()]);
    }

    /** وحسابٌ يرى كلَّ الشركات لا يُحصر بحفظ مديرٍ مقيَّد: قيدُه للمالك (v2.635.4) */
    public function test_an_account_with_no_limit_is_not_limited_by_its_editor(): void
    {
        $half = $this->person('half@test.local', ['users' => 1], [$this->a->id]);
        $this->save($half, $this->u);
        $this->assertSame([[], null], [(array) $this->u->fresh()->companies, $this->sees()]);
    }
}
