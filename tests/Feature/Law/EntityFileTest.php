<?php

namespace Tests\Feature\Law;

use App\Models\LegalEntity;
use App\Models\LegalEntityGrant;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** بدءُ الملفّ، وتغييرُه بتاريخ، وربطُه بشخصين، ومنحُ الوصول إليه وسحبُه */
class EntityFileTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    public function test_the_file_begins_from_what_the_company_page_says(): void
    {
        $this->actingAs($this->person(self::WRITE))->get(route('law.create', ['company' => $this->co->id]))->assertOk()
            ->assertSee('value="متجرُ الواحة"', false)->assertSee('value="448812"', false)->assertSee('value="2019-05-01"', false)->assertSee('value="KWD"', false)->assertSee('<option value="KW" selected>', false);
        // شركةٌ لا يكتب ملفَّها لا تُملأ منها
        $this->actingAs($this->person(self::WRITE, [$this->sister->id]))->get(route('law.create', ['company' => $this->co->id]))->assertOk()->assertDontSee('متجرُ الواحة');
        $this->actingAs($this->person(self::WRITE, [$this->sister->id]))->post(route('law.store'), ['company' => $this->co->id, 'name_ar' => 'كيان', 'country' => 'KW'])->assertNotFound();
        $this->assertSame(0, LegalEntity::query()->count());
    }

    public function test_what_does_not_hold_is_refused_by_name(): void
    {
        $u = $this->person(self::WRITE);
        $bad = fn (array $in) => $this->actingAs($u)->from(route('law.create'))->post(route('law.store'), $in + ['name_ar' => 'كيان', 'country' => 'KW']);
        $bad(['name_ar' => ''])->assertSessionHasErrors('name_ar');
        $bad(['country' => 'ZZ'])->assertSessionHasErrors('country');
        $bad(['currency' => 'ريال'])->assertSessionHasErrors('currency');
        $bad(['formed_on' => '2030-01-01'])->assertSessionHasErrors('formed_on');
        $bad(['formed_on' => '2020-02-31'])->assertSessionHasErrors('formed_on');
        $bad(['status' => 'dissolved'])->assertSessionHasErrors('dissolved_on');
        $bad(['kind' => 'planned', 'registration_no' => '12'])->assertSessionHasErrors('registration_no');
        $this->assertSame(0, LegalEntity::query()->count());
        $bad(['currency' => 'د.ك', 'registration_no' => '٤٤٨٨١٢'])->assertSessionHasNoErrors();
        $e = LegalEntity::query()->sole();
        $this->assertSame(['KWD', '448812', 'draft'], [$e->currency, $e->registration_no, $e->status]);
        // الرقمُ نفسُه في الدولة نفسِها كيانٌ واحد، ولو كُتب بفواصل. ومكانٌ منظِّمٌ آخرُ سجلٌّ آخر
        $bad(['name_ar' => 'غيره', 'registration_no' => '448812'])->assertSessionHasErrors('registration_no');
        $bad(['name_ar' => 'غيره', 'registration_no' => '448812', 'place' => 'المنطقة الحرّة'])->assertSessionHasNoErrors();
        // والاسمُ نفسُه يُسأل عنه
        $bad(['name_ar' => 'كيان'])->assertSessionHasErrors('another');
        $bad(['name_ar' => 'كيان', 'another' => '1'])->assertSessionHasNoErrors();
    }

    public function test_a_change_keeps_what_was_and_a_correction_does_not(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->person(self::WRITE);
        $save = fn (array $in) => $this->actingAs($u)->post(route('law.act', $e->id), ['do' => 'save'] + $in);
        $save(['name_ar' => 'الواحة القابضة', 'how' => 'change', 'from' => '2025-07-01'])->assertSessionHasNoErrors();
        $this->assertSame('الواحة القابضة', $e->fresh()->name_ar);
        $this->assertSame('شركة الواحة للتجارة ذ.م.م', EntityDesk::on($e->fresh(), '2025-06-30')->name_ar);
        $this->assertSame('الواحة القابضة', EntityDesk::on($e->fresh(), '2025-07-01')->name_ar);
        $page = $this->actingAs($u)->get(route('law.entity', [$e->id, 'on' => '2025-06-30']))->assertOk()->assertSee('هكذا كان الملفُّ في');
        $page->assertSee('شركة الواحة للتجارة ذ.م.م');

        // لا تغييرَ قبل آخر تغيير، ولا قبل التأسيس، ولا قادماً
        $save(['name_ar' => 'ثالث', 'how' => 'change', 'from' => '2025-01-01'])->assertSessionHasErrors('from');
        $save(['name_ar' => 'ثالث', 'how' => 'change', 'from' => '2027-03-11'])->assertSessionHasErrors('from');
        $save(['name_ar' => 'ثالث', 'how' => 'change'])->assertSessionHasErrors('from');
        $save(['name_ar' => 'ثالث', 'how' => 'correct'])->assertSessionHasErrors('reason');
        $save(['name_ar' => 'الواحة القابضة ش.م.ك', 'how' => 'correct', 'reason' => 'سقط الشكلُ القانونيّ من الاسم'])->assertSessionHasNoErrors();
        $this->assertSame('الواحة القابضة ش.م.ك', EntityDesk::on($e->fresh(), '2025-07-01')->name_ar, 'التصحيحُ يقول إن الاسم كان كذلك منذ تغيّر');
        $this->assertSame(1, $e->facts()->count());
        // والتدقيقُ يقول ما الذي تغيّر بلا وحدةٍ تكشفه في صفحة الشركة
        $a = DB::table('audits')->where('action', EntityDesk::AUDIT)->orderByDesc('id')->get();
        $this->assertCount(2, $a);
        $this->assertNull($a[0]->module);
        $this->assertSame($this->co->id, $a[0]->company_id);
    }

    public function test_an_entity_is_dissolved_never_deleted_and_a_draft_never_linked_is_deleted(): void
    {
        $u = $this->person(self::WRITE);
        $this->actingAs($u)->post(route('law.store'), ['name_ar' => 'فكرة', 'country' => 'KW'])->assertRedirect();
        $draft = LegalEntity::query()->sole();
        $this->fact($draft, 'branch', ['label' => 'x', 'country' => 'KW']);
        $this->actingAs($u)->post(route('law.act', $draft->id), ['do' => 'discard'])->assertRedirect(route('law.index'));
        $this->assertSame([0, 0, 0], [LegalEntity::query()->count(), DB::table('legal_entity_facts')->count(), DB::table('legal_entity_grants')->count()]);

        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->actingAs($u)->post(route('law.act', $e->id), ['do' => 'discard'])->assertSessionHasErrors('entity');
        $this->actingAs($u)->post(route('law.act', $e->id), ['do' => 'save', 'status' => 'dissolved', 'dissolved_on' => '2027-02-01', 'how' => 'change', 'from' => '2027-02-01'])->assertSessionHasNoErrors();
        $this->assertSame('dissolved', $e->fresh()->status);
        $this->expectException(\LogicException::class);
        $e->delete();
    }

    public function test_the_link_takes_two_people_a_confirmed_identity_and_what_was_seen(): void
    {
        $e = $this->entity(['status' => 'draft']);
        $proposer = $this->person(self::WRITE);
        $second = $this->person(self::WRITE);
        foreach ([$proposer, $second] as $u) LegalEntityGrant::query()->create(['legal_entity_id' => $e->id, 'user_id' => $u->id, 'areas' => ['private', 'write'], 'purpose' => 'كتابةُ الملفّ', 'starts_on' => '2027-01-01']);
        $this->confirmed($proposer)->post(route('law.act', $e->id), ['do' => 'propose', 'company' => $this->co->id, 'basis' => 'الرقمُ واحد'])->assertSessionHasNoErrors();
        $l = $e->links()->sole();
        $verify = ['do' => 'verify', 'link' => $l->id, 'seen' => $this->seen($l)];

        // الصفحةُ لا تعرض الزرَّ لمن اقترحه، وتقول لماذا
        $this->actingAs($proposer)->get(route('law.entity', $e->id))->assertOk()->assertDontSee('هما واحد، تحقّقتُ منه')->assertSee('فيتحقّق منه غيرُك');
        $this->confirmed($proposer)->post(route('law.act', $e->id), $verify)->assertSessionHasErrors('link');
        // وبلا تأكيد الهوية لا يقع شيء
        $this->flushSession();
        $this->actingAs($second)->post(route('law.act', $e->id), $verify)->assertRedirectContains(route('stepup.show'));
        $this->assertSame('proposed', $l->fresh()->state);
        // وما تغيّر بعد أن رآه لا يُتحقَّق منه
        $this->actingAs($this->owner);
        $this->co->update(['reg_no' => '999']);
        $this->confirmed($second)->post(route('law.act', $e->id), $verify)->assertSessionHasErrors('link');
        $this->confirmed($second)->post(route('law.act', $e->id), ['seen' => $this->seen($l)] + $verify)->assertSessionHasNoErrors();
        $this->assertSame([(string) $second->id, 'verified'], [$l->fresh()->verified_by, $l->fresh()->state]);
        $this->actingAs($this->person())->get(route('law.entity', $e->id))->assertOk()->assertSee('لا يُصحَّح من نفسه')->assertSee('999');
    }

    public function test_the_owner_may_verify_their_own_link_and_it_is_written_as_an_exception(): void
    {
        $e = $this->entity();
        $this->confirmed($this->owner)->post(route('law.act', $e->id), ['do' => 'propose', 'company' => $this->co->id])->assertSessionHasNoErrors();
        $l = $e->links()->sole();
        $this->confirmed($this->owner)->post(route('law.act', $e->id), ['do' => 'verify', 'link' => $l->id, 'seen' => $this->seen($l)])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('audits')->where('action', TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    public function test_a_company_has_one_living_entity(): void
    {
        [$a, $b] = [$this->entity(), $this->entity(['name_ar' => 'كيانٌ ثانٍ', 'registration_no' => '5'])];
        $l = $this->linked($a, $this->co);
        $this->confirmed($this->owner)->post(route('law.act', $b->id), ['do' => 'propose', 'company' => $this->co->id])->assertSessionHasErrors('company');
        $this->confirmed($this->owner)->post(route('law.act', $a->id), ['do' => 'unlink', 'link' => $l->id, 'reason' => 'انتقلت الشركةُ إلى كيانٍ آخر'])->assertSessionHasNoErrors();
        $this->assertSame(['ended', null], [$l->fresh()->state, $l->fresh()->live_key]);
        $this->confirmed($this->owner)->post(route('law.act', $b->id), ['do' => 'propose', 'company' => $this->co->id])->assertSessionHasNoErrors();
        // والقاعدةُ نفسُها تمنع ربطَين حيَّين ولو تسابق اثنان
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->linked($a, $this->co);
    }

    public function test_who_cannot_see_the_number_does_not_verify_the_link(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->sister);
        $l = LinkDesk::propose($this->owner, $e, (string) $this->co->id);
        $u = $this->person(self::WRITE, [$this->co->id, $this->sister->id]);
        $u->role->update(['field_rules' => ['companies' => ['regNo' => 'hide']]]);
        $this->actingAs($u->fresh())->get(route('law.entity', $e->id))->assertOk()->assertDontSee('هما واحد، تحقّقتُ منه');
        $this->confirmed($u->fresh())->post(route('law.act', $e->id), ['do' => 'verify', 'link' => $l->id, 'seen' => $this->seen($l)])->assertSessionHasErrors('link');
    }

    public function test_a_grant_opens_by_name_and_its_withdrawal_closes_everything(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->fact($e, 'shareholder', ['name' => 'سالم المالك', 'percentage' => '100']);
        $granter = $this->person(self::WRITE + ['lawGrant' => 1]);
        $u = $this->person(self::WRITE, [$this->off->id]);
        $give = ['do' => 'give', 'user' => $u->id, 'purpose' => 'مراجعةُ عقد التأسيس', 'from' => '2027-03-10', 'until' => '2027-03-31'];

        $this->flushSession();
        $this->actingAs($granter)->post(route('law.act', $e->id), $give)->assertRedirectContains(route('stepup.show'));
        $this->assertFalse(EntityScope::reaches($u, (string) $e->id));
        $this->confirmed($granter)->post(route('law.act', $e->id), $give)->assertSessionHasNoErrors();
        $this->assertTrue(EntityScope::reaches($u, (string) $e->id));
        // القراءةُ وحدَها، ولو حمل دورُه الخاصَّ والكتابة
        $this->assertSame([false, false], [EntityScope::seesPrivate($u, $e), EntityScope::mayWrite($u, $e)]);
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertOk()->assertDontSee('سالم المالك');

        // الجديدةُ تحلّ محلَّ القائمة، والقديمةُ محفوظة
        $this->confirmed($granter)->post(route('law.act', $e->id), ['areas' => ['private']] + $give)->assertSessionHasNoErrors();
        $this->assertSame([2, 1], [$e->grants()->count(), $e->grants()->whereNull('revoked_at')->count()]);
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertOk()->assertSee('سالم المالك');

        $g = $e->grants()->whereNull('revoked_at')->sole();
        $this->confirmed($granter)->post(route('law.act', $e->id), ['do' => 'take', 'grant' => $g->id, 'reason' => 'انتهت المراجعة'])->assertSessionHasNoErrors();
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertStatus(403);
        $this->assertSame([], EntityScope::ids($u));
        $this->assertSame(['PERMISSION_CHANGED', 'PERMISSION_CHANGED', 'PERMISSION_CHANGED'], DB::table('audits')->whereIn('action', [GrantDesk::GIVEN, GrantDesk::TAKEN])->orderBy('id')->pluck('category')->all());
    }

    public function test_a_grant_never_gives_more_or_longer_than_the_giver_has(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $giver = $this->person(['v' => 1, 'lawView' => 1, 'lawGrant' => 1]);
        $u = $this->person(self::WRITE, [$this->off->id]);
        $ok = ['user' => (string) $u->id, 'purpose' => 'مراجعةُ عقد التأسيس'];
        $no = function (array $in, string $field) use ($giver, $e) {
            try {
                GrantDesk::give($giver, $e, $in);
                $this->fail('أُعطي ما لا يُعطى: ' . $field);
            } catch (\Illuminate\Validation\ValidationException $x) {
                $this->assertArrayHasKey($field, $x->errors());
            }
        };
        $no(['areas' => ['private']] + $ok, 'areas');
        $no(['areas' => ['write']] + $ok, 'areas');
        $no(['user' => (string) $giver->id] + $ok, 'user');
        $no(['user' => (string) $this->person()->id] + $ok, 'user');          // يصله من شركته
        $no(['purpose' => 'قصير'] + $ok, 'purpose');
        $no(['from' => '2027-03-01'] + $ok, 'from');
        $no(['until' => '2027-03-01'] + $ok, 'until');
        // من دخل بمنحةٍ تنتهي لا يعطي ما هو أطول
        $guest = $this->person(['v' => 1, 'lawView' => 1, 'lawGrant' => 1], [$this->off->id]);
        GrantDesk::give($this->owner, $e, ['user' => (string) $guest->id, 'purpose' => 'مراجعةُ عقد التأسيس', 'until' => '2027-04-01']);
        foreach ([null, '2027-04-02'] as $until) {
            try {
                GrantDesk::give($guest, $e, ['until' => $until] + $ok);
                $this->fail('منحةٌ أطولُ من منحة مانحها');
            } catch (\Illuminate\Validation\ValidationException $x) {
                $this->assertArrayHasKey('until', $x->errors());
            }
        }
        GrantDesk::give($guest, $e, ['until' => '2027-04-01'] + $ok);
        // وتنتهي من نفسها بعد آخر يومٍ فيها
        $this->travelTo('2027-04-01 23:00');
        $this->assertTrue(EntityScope::reaches($u, (string) $e->id));
        $this->travelTo('2027-04-02 08:00');
        $this->assertFalse(EntityScope::reaches($u, (string) $e->id));
    }

    public function test_what_opens_or_closes_the_file_asks_who_is_there_after_the_right_and_before_the_write(): void
    {
        $e = $this->entity();
        $verified = $this->linked($e, $this->co);
        $proposed = LinkDesk::propose($this->owner, $e, (string) $this->sister->id);
        $grant = GrantDesk::give($this->owner, $e, ['user' => (string) $this->person(self::READ, [$this->off->id])->id, 'purpose' => 'مراجعةُ عقد التأسيس']);
        $company = \App\Models\Company::create(['name_ar' => 'شركةٌ ثالثة', 'country' => 'الكويت', 'status' => 'نشطة']);
        \App\Support\Platform\CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $company->id, true, 'تجربة');
        $doors = ['propose' => ['company' => (string) $company->id], 'verify' => ['link' => (string) $proposed->id, 'seen' => $this->seen($proposed)], 'unlink' => ['link' => (string) $verified->id, 'reason' => 'انتقلت الشركة'],
            'give' => ['user' => (string) $this->person(self::READ, [$this->off->id])->id, 'purpose' => 'مراجعةُ عقد التأسيس'], 'take' => ['grant' => (string) $grant->id, 'reason' => 'انتهت المراجعة']];
        $state = fn () => [$e->links()->orderBy('id')->pluck('state', 'id')->all(), $e->grants()->whereNull('revoked_at')->count()];
        $was = $state();
        $writer = $this->person(self::WRITE + ['lawGrant' => 1], [$this->co->id, $this->sister->id, $company->id]);
        foreach ($doors as $do => $in) {
            $this->flushSession();
            // من لا يحقّ له يُردّ، ولا يُسأل عن رمز
            $this->actingAs($this->person())->post(route('law.act', $e->id), ['do' => $do] + $in)->assertForbidden();
            $this->actingAs($writer)->post(route('law.act', $e->id), ['do' => $do] + $in)->assertRedirectContains(route('stepup.show'));
            $this->assertSame($was, $state(), $do);
        }
        // وردُّ الاقتراح لا يسأل، ولا ما لن يُقبل: من اقترح لا يتحقّق
        $mine = $this->unasked(fn () => LinkDesk::propose($writer, $e, (string) $company->id));
        $this->actingAs($writer)->post(route('law.act', $e->id), ['do' => 'verify', 'link' => $mine->id, 'seen' => $this->seen($mine)])->assertSessionHasErrors('link');
        $this->actingAs($writer)->post(route('law.act', $e->id), ['do' => 'unlink', 'link' => $proposed->id, 'reason' => 'ليستا واحدة'])->assertSessionHasNoErrors();
        $this->assertSame('refused', $proposed->fresh()->state);
    }

    public function test_the_access_page_is_for_who_grants(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $reader = $this->person();
        $this->actingAs($reader)->get(route('law.entity', [$e->id, 'tab' => 'access']))->assertOk()->assertDontSee('وصولٌ باسم الشخص');
        $this->actingAs($this->person(self::WRITE + ['lawGrant' => 1]))->get(route('law.entity', [$e->id, 'tab' => 'access']))->assertOk()->assertSee('وصولٌ باسم الشخص')->assertSee($reader->name);
        $this->actingAs($reader)->post(route('law.act', $e->id), ['do' => 'take', 'grant' => $reader->id, 'reason' => 'سببٌ ما'])->assertForbidden();
    }
}
