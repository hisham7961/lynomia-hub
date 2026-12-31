<?php

namespace Tests\Feature\Platform;

use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\HubNotification;
use App\Models\Role;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyAuthority;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Security\StepUp;
use App\Support\Security\PermissionInspector;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** D-017: من يزيد فعلاً في شركة، ولمن، وإلى متى. ولا يزيد أحدٌ ما لا يملكه فيها، ولا لنفسه. */
class CompanyPermissionDeskTest extends TestCase
{
    private const WHY = 'محاسبُ الشركة الأولى';

    private Company $a;

    private Company $b;

    private User $admin;

    private User $kid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
        $full = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
        $this->admin = $this->person('admin@test.local', ['fin' => $full, 'assets' => $full, 'purchases' => $full + ['approve' => 1], 'banks' => ['v' => 1]], [], ['users' => 1]);
        $this->kid = $this->person('kid@test.local', ['fin' => ['v' => 1, 'a' => 1], 'assets' => ['v' => 1], 'purchases' => ['v' => 1]], [$this->a, $this->b]);
    }

    /** @param array<string, array<string, int>> $matrix @param list<Company> $companies @param array<string, int> $flags */
    private function person(string $mail, array $matrix = ['fin' => ['v' => 1]], array $companies = [], array $flags = []): User
    {
        $role = Role::create(['name' => 'دور ' . $mail, 'scope' => 'all', 'flags' => $flags, 'matrix' => $matrix]);

        return User::create(['name' => 'شخص ' . $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies ? array_map(fn ($c) => $c->id, $companies) : null]);
    }

    /** @param list<string> $ops */
    private function allow(array $ops = ['e'], string $module = 'fin', ?User $to = null, ?User $by = null, ?Company $co = null, ?Carbon $until = null, string $why = self::WHY): ?string
    {
        StepUp::stamp();

        return CompanyGrantDesk::allow($by ?? $this->admin, $to ?? $this->kid, ($co ?? $this->a)->id, $module, $ops, $until, $why);
    }

    // ── من الشاشة ──

    public function test_it_is_given_from_the_account_page_in_two_steps_and_taken_back_with_a_reason(): void
    {
        $page = route('users.edit', $this->kid);
        $html = (string) $this->actingAs($this->admin)->get($page)->assertOk()->getContent();
        $part = substr($html, (int) strpos($html, 'id="acts"'));
        $this->assertStringContainsString('name="co"', $part);
        $this->assertStringContainsString('value="fin"', $part);
        $this->assertStringNotContainsString('name="ops[]"', $part);

        // الخطوةُ الثانية: ما ينقصه في الوحدة وحدَه، وما له من دوره يُقال
        $html = (string) $this->get($page . '?co=' . $this->a->id . '&mod=fin')->assertOk()->getContent();
        $part = substr($html, (int) strpos($html, 'id="acts"'));
        preg_match_all('~name="ops\[\]" value="([^"]+)"~', $part, $m);
        $this->assertSame(['e', 'd', 'attach'], $m[1]);
        $this->assertStringContainsString('عرض، إضافة', $part);

        $send = ['co' => $this->a->id, 'mod' => 'fin', 'ops' => ['e'], 'ends_on' => now()->addDays(9)->toDateString(), 'reason' => self::WHY];
        $this->post(route('users.grants.allow', $this->kid), ['reason' => 'قصير'] + $send)->assertSessionHasErrors('reason', null, 'acts')
            ->assertRedirect($page . '?co=' . $this->a->id . '&mod=fin#acts');
        // الحقُّ أوّلاً، ثم «من أنت»، ثم الكتابة
        $this->post(route('users.grants.allow', $this->kid), $send)->assertRedirectContains(route('stepup.show', [], false));
        $this->assertSame(0, UserCompanyPermission::count());
        $this->identityConfirmed()->post(route('users.grants.allow', $this->kid), $send)->assertSessionHasNoErrors()->assertRedirect($page . '#acts');
        $g = UserCompanyPermission::where('user_id', $this->kid->id)->sole();
        $this->assertSame([['e'], $this->admin->id, '23:59:59'], [$g->ops, $g->granted_by, $g->ends_at->format('H:i:s')]);
        $this->assertSame([$this->a->id], CompanyAuthority::companies($this->kid->fresh(), 'fin', 'e'));
        $this->get($page)->assertOk()->assertSee(self::WHY)->assertSee('شركة النخيل');

        $this->post(route('users.grants.disallow', [$this->kid, $g->id]))->assertSessionHasErrors('take_back_reason', null, 'acts');
        $this->post(route('users.grants.disallow', [$this->kid, $g->id]), ['take_back_reason' => 'انتقل إلى قسمٍ آخر'])->assertSessionHasNoErrors();
        $this->assertSame([], CompanyAuthority::companies($this->kid->fresh(), 'fin', 'e'));
        $this->assertSame('ended', CompanyGrantDesk::disallow($this->admin, $g->fresh(), 'مرةً أخرى'));

        foreach ([CompanyGrantDesk::ALLOWED, CompanyGrantDesk::DISALLOWED] as $act) {
            $e = AuditEntry::where('action', $act)->sole();
            $this->assertSame([$this->admin->id, $this->kid->id, 'PERMISSION_CHANGED'], [(string) $e->user_id, (string) $e->record_id, $e->category]);
        }
        $told = HubNotification::where('user_id', $this->kid->id)->where('kind', 'security')->orderBy('created_at')->orderBy('id')->pluck('text');
        $this->assertCount(2, $told);
        $this->assertStringContainsString('شركة النخيل', $told->implode(' '));
    }

    // ── من يمنح، ولمن ──

    public function test_nobody_gives_without_the_flag_or_to_themselves_or_to_who_it_does_not_serve(): void
    {
        $this->assertSame('not_yours', $this->allow(by: $this->employee));
        $this->actingAs($this->employee)->post(route('users.grants.allow', $this->kid), ['co' => $this->a->id, 'mod' => 'fin', 'ops' => ['e'], 'reason' => self::WHY])->assertForbidden();
        $this->assertSame('own_account', $this->allow(to: $this->admin));
        $this->actingAs($this->admin)->post(route('users.grants.allow', $this->admin), ['co' => $this->a->id, 'mod' => 'banks', 'ops' => ['e'], 'reason' => self::WHY])->assertForbidden();
        $this->assertSame('owner_account', $this->allow(to: $this->owner));
        $client = $this->person('client@test.local');
        $client->forceFill(['account_type' => 'client'])->save();
        $this->assertSame('client_account', $this->allow(to: $client));
        $off = $this->person('off@test.local');
        $off->forceFill(['status' => 'موقوف'])->save();
        $this->assertSame('account_off', $this->allow(to: $off));
        $this->assertSame(0, UserCompanyPermission::count());
    }

    public function test_nobody_gives_what_they_do_not_hold_in_that_company(): void
    {
        $two = $this->person('two@test.local', ['fin' => ['v' => 1], 'banks' => ['v' => 1]], [$this->a, $this->b]);
        $this->assertSame('acts_not_yours', $this->allow(['e'], 'banks', $two));
        $this->assertSame('acts_not_yours', $this->allow(['bankPost'], 'banks', $two));

        // من يملكه في شركةٍ واحدة يمنحه فيها وحدَها، ولا يمنحه إلى ما بعد موعده
        $half = $this->person('half@test.local', ['fin' => ['v' => 1]], [$this->a, $this->b], ['users' => 1]);
        $this->assertSame('acts_not_yours', $this->allow(by: $half, to: $two));
        $this->assertNull($this->allow(to: $half, until: now()->addDays(5)));
        $this->assertSame('acts_not_yours', $this->allow(by: $half, to: $two, co: $this->b));
        $this->assertSame('acts_longer_than_yours', $this->allow(by: $half, to: $two));
        $this->assertSame('acts_longer_than_yours', $this->allow(by: $half, to: $two, until: now()->addDays(6)));
        $this->assertNull($this->allow(by: $half, to: $two, until: now()->addDays(4)));

        // وشركةٌ لا يراها كشركةٍ لا وجود لها
        $only = $this->person('only@test.local', ['fin' => ['v' => 1, 'e' => 1]], [$this->a], ['users' => 1]);
        $this->assertSame('company_unseen', $this->allow(by: $only, co: $this->b));
        $this->assertSame('company_unseen', CompanyGrantDesk::allow($only, $this->kid, 'لا-وجود-لها', 'fin', ['e'], null, self::WHY));

        // وشركةٌ له هو بموعدٍ لا يُزاد فيها إلى ما بعده
        $this->assertNull(CompanyGrantDesk::give($this->admin, $only, [$this->b->id], null, now()->addDays(3), self::WHY));
        $this->assertSame('longer_than_yours', $this->allow(by: $only, co: $this->b));
        $this->assertNull($this->allow(by: $only, co: $this->b, until: now()->addDays(2)));
    }

    public function test_it_must_serve_who_gets_it(): void
    {
        $this->assertSame('company_shut', $this->allow(to: $this->person('one@test.local', ['fin' => ['v' => 1]], [$this->b])));
        $this->assertSame('module_shut', $this->allow(to: $this->person('blind@test.local', ['tasks' => ['v' => 1]], [$this->a])));
        $this->assertSame('acts_in_role', $this->allow(['a']));
        $this->assertSame('approve_alone', $this->allow(['approve'], 'purchases'));
        $this->assertNull($this->allow(['e', 'approve'], 'purchases'));
        foreach ([['v'], ['export'], ['x']] as $ops) $this->assertSame('acts_unknown', $this->allow($ops));
        $this->assertSame('acts_unknown', $this->allow(['e'], 'users'));
        $this->assertSame('acts_unknown', $this->allow(['e'], 'companies'));
        $this->assertSame('acts_unknown', $this->allow(['e'], 'لا-وحدة'));
        $this->assertSame('no_acts', $this->allow([]));
        $this->assertSame('reason_short', $this->allow(why: 'قصير'));
        $this->assertSame('end_passed', $this->allow(until: now()->subMinute()));

        // شركةٌ له بموعد: الفعلُ فيها ينتهي معها
        $guest = $this->person('guest@test.local', ['fin' => ['v' => 1]], [$this->b]);
        $this->assertNull(CompanyGrantDesk::give($this->admin, $guest, [$this->a->id], null, $until = now()->addDays(3), self::WHY));   // موعدٌ واحد: ثانيتان مختلفتان موعدان
        $this->assertSame('longer_than_theirs', $this->allow(to: $guest));
        $this->assertNull($this->allow(to: $guest, until: $until));
    }

    public function test_a_newer_one_replaces_the_standing_one_of_the_same_module_only(): void
    {
        $this->assertNull($this->allow(['e', 'd']));
        $this->assertNull($this->allow(['e'], 'assets'));
        $this->assertNull($this->allow(['e'], co: $this->b));
        $this->assertNull($this->allow(['e']));
        $this->assertSame([[$this->a->id, $this->b->id], [$this->a->id]], [collect(CompanyAuthority::companies($this->kid, 'fin', 'e'))->sort()->values()->all() === collect([$this->a->id, $this->b->id])->sort()->values()->all() ? [$this->a->id, $this->b->id] : [], CompanyAuthority::companies($this->kid, 'assets', 'e')]);
        $this->assertSame([], CompanyAuthority::companies($this->kid, 'fin', 'd'));
        $this->assertSame(1, UserCompanyPermission::whereNotNull('revoked_at')->count());
    }

    // ── يزول مع شركته ──

    public function test_it_ends_for_good_when_the_company_is_taken_from_the_account(): void
    {
        $this->assertNull($this->allow());
        $save = fn (array $companies) => $this->actingAs($this->owner)->put(route('users.update', $this->kid), ['name' => $this->kid->name, 'email' => $this->kid->email,
            'role_id' => $this->kid->role_id, 'status' => 'نشط', 'companies' => $companies])->assertSessionHasNoErrors();
        $save([$this->b->id]);
        $this->assertNotNull(UserCompanyPermission::sole()->revoked_at);
        $save([$this->a->id, $this->b->id]);
        $this->assertSame([], CompanyAuthority::companies($this->kid->fresh(), 'fin', 'e'));

        // وسحبُ شركةٍ كانت بموعد كذلك
        $guest = $this->person('guest@test.local', ['fin' => ['v' => 1]], [$this->b]);
        $give = fn () => CompanyGrantDesk::give($this->admin, $guest, [$this->a->id], null, now()->addDays(3), self::WHY);
        $this->assertNull($give());
        $this->assertNull($this->allow(to: $guest, until: now()->addDays(2)));
        $this->assertSame([$this->a->id], CompanyAuthority::companies($guest, 'fin', 'e'));
        $this->assertNull(CompanyGrantDesk::takeBack($this->admin, UserCompanyGrant::where('user_id', $guest->id)->sole(), 'عاد الزميل'));
        $this->assertNull($give());
        $this->assertSame([], CompanyAuthority::companies($guest, 'fin', 'e'));
    }

    // ── ما يُعرض ──

    public function test_the_page_names_no_company_its_reader_does_not_see(): void
    {
        $this->assertNull($this->allow(co: $this->b));
        $only = $this->person('only@test.local', ['fin' => ['v' => 1, 'e' => 1]], [$this->a], ['users' => 1]);
        $html = (string) $this->actingAs($only)->get(route('users.edit', $this->kid) . '?co=' . $this->b->id . '&mod=fin')->assertOk()->getContent();
        $part = substr($html, (int) strpos($html, 'id="acts"'));
        $this->assertStringNotContainsString('الصفصاف', $part);
        $this->assertStringNotContainsString('name="ops[]"', $part);
        $g = UserCompanyPermission::sole();
        $this->post(route('users.grants.disallow', [$this->kid, $g->id]), ['take_back_reason' => 'أغلقها'])->assertNotFound();
        $this->assertNull($g->fresh()->revoked_at);
        // وما لا تملك أن تزيده لا يُعرض زرُّه
        $this->assertNull($this->allow());
        $this->kid->role->update(['matrix' => ['fin' => ['v' => 1], 'purchases' => ['v' => 1]]]);
        $this->actingAs($only)->get(route('users.edit', $this->kid) . '?co=' . $this->a->id . '&mod=purchases')->assertOk()->assertSee('لا تملكه أنت في هذه الشركة')->assertDontSee('name="ops[]"', false);
    }

    public function test_the_inspector_says_where_the_right_came_from_and_when_it_ends(): void
    {
        $until = now()->addDays(20);
        $this->assertNull($this->allow(until: $until));
        $x = PermissionInspector::explain($this->kid, 'fin', 'e');
        $this->assertSame([true, 'IN_COMPANY'], [$x['allowed'], $x['state']]);
        $this->assertStringContainsString('شركة النخيل', $x['reason']);
        $this->assertStringContainsString($until->format('Y-m-d'), $x['reason']);
        $this->assertStringContainsString($this->admin->name, implode(' ', array_column($x['chain'], 'detail')));
        $this->assertSame('DENIED_ROLE', PermissionInspector::explain($this->kid, 'fin', 'd')['state']);
        $this->assertSame('ALLOWED', PermissionInspector::explain($this->kid, 'fin', 'a')['state']);

        // والمصفوفةُ لا تُضيء ما ليس له في كلِّ ما يراه
        $row = collect(PermissionInspector::moduleMatrix($this->kid))->flatMap(fn ($g) => $g['rows'])->firstWhere('key', 'fin');
        $this->assertSame([true, true, false, false], [$row['v'], $row['a'], $row['e'], $row['d']]);
        $this->actingAs($this->owner)->get(route('access.index', ['user' => $this->kid->id, 'module' => 'fin', 'op' => 'e']))->assertOk()
            ->assertSee('ما زِيد له في شركاتٍ بعينها')->assertSee($until->format('Y-m-d'));
        $this->assertSame([], PermissionInspector::added($this->viewer));

        $this->travel(21)->days();
        $this->assertSame('DENIED_ROLE', PermissionInspector::explain($this->kid, 'fin', 'e')['state']);
    }

    /** ما زِيد في شركةٍ لا يصير دوراً يُمنح لغيره: دورٌ فيه تعديلُ الماليّة يبقى لمن يملكه بدوره */
    public function test_a_right_in_one_company_does_not_let_its_holder_give_a_role(): void
    {
        $half = $this->person('half@test.local', ['fin' => ['v' => 1], 'assets' => ['v' => 1]], [$this->a], ['users' => 1]);
        $this->assertNull($this->allow(to: $half));
        $strong = Role::create(['name' => 'محاسب', 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1, 'e' => 1]]]);
        $this->actingAs($half)->put(route('users.update', $this->kid), ['name' => $this->kid->name, 'email' => $this->kid->email, 'role_id' => $strong->id, 'status' => 'نشط'])->assertForbidden();
        $this->assertNotSame($strong->id, $this->kid->fresh()->role_id);
        // ومن يعدّل الأصولَ في شركةٍ يمنح إسنادَ العهدة فيها: الأولى تشمل الثانية
        $this->assertNull($this->allow(['e'], 'assets', $half));
        $this->assertNull($this->allow(['custodyAssign'], 'assets', $this->kid, $half));
        $this->assertSame(0, Asset::count());
    }

    /** المحصورُ بمشاريعه يعدّل فواتيرَها وحدَها ولو حمل دورُه الخانة، فلا يزيد لغيره تعديلَ فواتير الشركة كلِّها. ولا يُعرض عليه */
    public function test_who_is_limited_to_projects_or_clients_does_not_give_a_right_over_a_whole_company(): void
    {
        $near = $this->person('near@test.local', ['fin' => ['v' => 1, 'e' => 1]], [], ['users' => 1]);
        $near->role->update(['scope' => 'proj']);
        $of = $this->person('of@test.local', ['fin' => ['v' => 1, 'e' => 1]], [], ['users' => 1]);
        $c = \App\Models\Client::create(['name' => 'عميل', 'company_id' => $this->a->id]);
        \App\Models\ClientMembership::create(['client_id' => $c->id, 'user_id' => $of->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        $this->assertNotNull(hub_client_ids($of->fresh()));
        $to = $this->person('to@test.local', ['fin' => ['v' => 1]], [$this->a]);
        foreach ([$near, $of] as $by) {
            $by = $by->fresh();
            $this->assertSame('acts_not_yours', $this->allow(to: $to, by: $by), $by->email);
            $this->assertSame([], CompanyGrantDesk::sheet($by, $to, $this->a->id, 'fin')['acts']['ops'] ?? []);
        }
        $this->assertNull($this->allow(to: $to));
    }

    /** ومن كان يرى الكلَّ ثم قُصر على قائمته ينتهي ما زِيد له خارجها */
    public function test_it_ends_when_all_companies_becomes_a_list(): void
    {
        $wide = $this->person('wide@test.local');
        $wide->forceFill(['company_reach' => 'all'])->save();
        $this->assertNull($this->allow(to: $wide));
        $wide->fresh()->forceFill(['company_reach' => 'listed'])->save();
        $this->assertNotNull(UserCompanyPermission::where('user_id', $wide->id)->sole()->revoked_at);
    }

    /**
     * **كما هو اليومَ في المنشور (قبل هذه الدفعة)، وينتظر قرارَ المالك:** المحصورُ بمشاريعه لا يقرأ فواتيرَ الشركة، ومع
     * ذلك يفتحها بموعدٍ لمن يقرأ الماليّة. ومن شاشة المستخدم يُردّ: لا يغيّر شركاتِ حسابٍ أوسعَ منه.
     */
    public function test_who_is_limited_to_projects_does_not_open_a_company_to_who_sees_it_whole(): void
    {
        \App\Models\FinDocument::create(['doc_no' => 'INV-B9', 'kind' => 'فاتورة مبيعات', 'partner' => 'طرف', 'date' => now()->toDateString(), 'total' => 5, 'amount' => 5, 'paid' => 0, 'state' => 'مرسلة', 'currency' => 'KWD', 'company_id' => $this->b->id]);
        $near = $this->person('near@test.local', ['fin' => ['v' => 1], 'users' => ['v' => 1]], [], ['users' => 1]);
        $near->role->update(['scope' => 'proj']);
        $near = $near->fresh();
        $to = $this->person('to@test.local', ['fin' => ['v' => 1]], [$this->a]);
        $sees = fn (User $u) => $this->actingAs($u->fresh())->get('/m/fin')->assertOk()->getContent();
        $this->assertStringNotContainsString('INV-B9', $sees($near));
        $this->assertStringNotContainsString('INV-B9', $sees($to));
        $this->actingAs($near)->put(route('users.update', $to), ['name' => $to->name, 'email' => $to->email, 'role_id' => $to->role_id, 'status' => 'نشط', 'companies' => [$this->a->id, $this->b->id]]);
        $this->assertSame([$this->a->id], $to->fresh()->companies);
        $this->assertSame('reaches_further', CompanyGrantDesk::give($near, $to, [$this->b->id], null, now()->addDays(3), self::WHY));
        $this->assertStringNotContainsString('INV-B9', $sees($to));
    }

    // ── ينتهي مع ما بُني عليه ولا يعود بعودته ──

    /** @return array<string, array{\Closure(self): void, \Closure(self): void}> ما يُغلق، وما يعيده كما كان */
    public static function closings(): array
    {
        $set = fn (array $x) => fn (self $t) => $t->kid->fresh()->fill($x)->save();

        return [
            'دورٌ آخر' => [fn (self $t) => $t->kid->fresh()->forceFill(['role_id' => $t->admin->role_id])->save(), fn (self $t) => $t->kid->fresh()->forceFill(['role_id' => $t->kid->role_id])->save()],
            'الوحدةُ حُجبت عن دوره' => [fn (self $t) => $t->kid->role->update(['matrix' => ['assets' => ['v' => 1]]]), fn (self $t) => $t->kid->role->update(['matrix' => ['fin' => ['v' => 1, 'a' => 1], 'assets' => ['v' => 1]]])],
            'أُوقف' => [$set(['status' => 'موقوف']), $set(['status' => 'نشط'])],
            'حُذف' => [fn (self $t) => $t->kid->fresh()->delete(), fn (self $t) => User::withTrashed()->find($t->kid->id)->restore()],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closings')]
    public function test_it_ends_with_the_role_or_the_account_and_does_not_come_back(\Closure $shut, \Closure $back): void
    {
        $this->assertNull($this->allow());
        // ما لا يغلق شيئاً لا يُنهيه
        $this->kid->fresh()->fill(['name' => 'اسمٌ آخر'])->save();
        $this->kid->role->update(['matrix' => ['fin' => ['v' => 1, 'a' => 1], 'assets' => ['v' => 1]]]);
        $this->assertNull(UserCompanyPermission::sole()->revoked_at);
        $shut($this);
        $this->assertNotNull(UserCompanyPermission::sole()->revoked_at);
        $back($this);
        $this->assertSame([], CompanyAuthority::companies(User::findOrFail($this->kid->id), 'fin', 'e'));
    }

    public function test_it_does_not_come_back_with_an_account_whose_end_had_passed(): void
    {
        $this->kid->forceFill(['expires_at' => now()->addDays(2)->toDateString()])->save();
        $this->assertNull($this->allow());
        $this->kid->fresh()->forceFill(['expires_at' => now()->addDays(4)->toDateString()])->save();
        $this->assertNull(UserCompanyPermission::sole()->revoked_at, 'مُدّد وهو يعمل');
        $this->travel(6)->days();
        $this->kid->fresh()->forceFill(['expires_at' => now()->addDays(4)->toDateString()])->save();
        $this->assertSame([], CompanyAuthority::companies($this->kid->fresh(), 'fin', 'e'));
    }

    public function test_it_ends_on_the_day_a_later_grant_narrows_the_account(): void
    {
        $wide = $this->person('wide@test.local');
        $this->assertNull($this->allow(to: $wide));
        $this->assertNull($this->allow(to: $wide, co: $this->b));
        $from = now()->addDays(2)->startOfSecond();
        $this->assertNull(CompanyGrantDesk::give($this->admin, $wide, [$this->a->id], $from, now()->addDays(5), 'صار لشركةٍ واحدة', true));
        $both = [$this->a->id, $this->b->id];
        $this->assertEqualsCanonicalizing($both, CompanyAuthority::companies($wide->fresh(), 'fin', 'e'), 'إلى يومه كما كان');
        $this->travel(3)->days();
        $this->assertSame([$this->a->id], CompanyAuthority::companies($wide->fresh(), 'fin', 'e'));
        $this->travel(3)->days();
        $this->assertNull(CompanyGrantDesk::give($this->admin, $wide, $both, null, now()->addDays(5), 'عادت له الشركتان'));
        $this->assertSame([], CompanyAuthority::companies($wide->fresh(), 'fin', 'e'));
    }
}
