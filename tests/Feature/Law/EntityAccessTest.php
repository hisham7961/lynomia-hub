<?php

namespace Tests\Feature\Law;

use App\Models\Client;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityGrant;
use App\Models\Role;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/** من يصل إلى الكيان وما فيه، ومن لا يصل */
class EntityAccessTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    public function test_one_entity_behind_two_companies_opens_to_the_readers_of_either(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->linked($e, $this->sister);
        $this->assertSame([(string) $e->id], EntityScope::ids($this->person()));
        $both = $this->person(self::READ, [$this->sister->id]);
        $this->assertSame([(string) $e->id], EntityScope::ids($both));
        // يرى شركتَه باسمها، والأخرى عدداً
        $page = $this->actingAs($both)->get(route('law.entity', $e->id))->assertOk();
        $page->assertSee('توصيلُ الواحة')->assertDontSee('متجرُ الواحة')->assertSee('شركة واحدة لا تظهر لحسابك');
    }

    public function test_a_proposed_or_an_ended_link_opens_nothing(): void
    {
        $e = $this->entity();
        $l = LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $this->co->id, 'created_by' => $this->owner->id]);
        $u = $this->person(self::WRITE);
        foreach (['proposed', 'refused', 'ended'] as $state) {
            $l->update(['state' => $state]);
            $this->assertSame([], EntityScope::ids($u), $state);
            $this->actingAs($u)->get(route('law.entity', $e->id))->assertNotFound();
        }
        $l->update(['state' => 'verified']);
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertOk();
    }

    public function test_every_screen_is_closed_to_who_may_not_read_it(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $f = $this->fact($e, 'branch', ['label' => 'فرعُ السالمية', 'country' => 'KW']);
        $screens = [route('law.entity', $e->id), route('law.entity', [$e->id, 'tab' => 'log']), route('law.edit', $e->id), route('law.fact', ['of' => 'entity', 'id' => $e->id, 'fact' => $f->id]), route('law.company', $this->co->id)];
        // شركةٌ أخرى: ٤٠٤ بلا فرقٍ عن غياب الكيان
        $foreign = $this->person(self::WRITE, [$this->sister->id]);
        foreach ($screens as $url) $this->actingAs($foreign)->get($url)->assertNotFound();
        $this->actingAs($foreign)->post(route('law.act', $e->id), ['do' => 'save', 'name_ar' => 'غيره'])->assertNotFound();
        $this->actingAs($foreign)->post(route('law.fact.save', ['of' => 'entity', 'id' => $e->id]), ['do' => 'withdraw', 'fact' => $f->id, 'reason' => 'سببٌ طويل'])->assertNotFound();
        $this->actingAs($foreign)->get(route('law.index'))->assertOk()->assertDontSee('شركة الواحة للتجارة');

        // يرى الشركةَ ولا يحمل المفتاح، ومن لا يرى الشركاتِ أصلاً، والعميل
        $plain = $this->person(['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]);
        $blind = $this->person(['lawView' => 1, 'lawPrivate' => 1]);
        foreach ([$plain, $blind, $this->client()] as $u) foreach ([route('law.index'), ...$screens] as $url) $this->assertContains($this->actingAs($u)->get($url)->status(), [302, 403, 404], $url);
        $this->assertNull(EntityScope::forCompany($plain, (string) $this->co->id));
        $this->actingAs($plain)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertDontSee('الكيان القانوني')->assertDontSee('شركة الواحة للتجارة');
    }

    public function test_a_company_whose_feature_is_off_shows_nothing_to_anyone(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->person(self::WRITE);
        $this->actingAs($u)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertSee('الكيان القانوني')->assertSee('شركة الواحة للتجارة');
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'إيقاف');
        foreach ([$u, $this->owner] as $x) {
            $this->assertSame([], EntityScope::ids($x));
            foreach ([route('law.entity', $e->id), route('law.company', $this->co->id)] as $url) $this->assertContains($this->actingAs($x)->get($url)->status(), [403, 404], $url);
            $this->actingAs($x)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertDontSee('الكيان القانوني');
        }
        // مطفأةٌ لكلِّ شركة: لا شاشةَ أصلاً، ولا رابطَ في القائمة
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->sister->id, false, 'إيقاف');
        $this->actingAs($this->owner)->get(route('law.index'))->assertNotFound();
        $this->assertNotContains('lawc', array_column(hub_top_links($this->owner), 'key'));
    }

    public function test_two_companies_with_the_same_registration_number_do_not_open_each_other(): void
    {
        // للشركتين الرقمُ نفسُه، والكيانُ مربوطٌ بإحداهما
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->person(self::READ, [$this->sister->id]);
        $this->actingAs($u)->get(route('m.show', ['companies', $this->sister->id]))->assertOk()->assertSee('لم يُكتب الشخصُ القانونيّ')->assertDontSee('شركة الواحة للتجارة');
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertNotFound();
    }

    public function test_who_is_limited_to_projects_or_clients_does_not_read_a_company_wide_file(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->assertSame([], EntityScope::ids($this->person(self::READ, null, ['scope' => 'proj'])));
        $u = $this->person();
        $u->update(['clients' => [Client::create(['name' => 'عميل'])->id]]);
        $this->assertSame([], EntityScope::ids($u->fresh()));
    }

    public function test_the_private_part_is_never_loaded_for_who_does_not_hold_its_key(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->fact($e, 'shareholder', ['name' => 'سالم المالك', 'percentage' => '100']);
        $this->fact($e, 'bank_account', ['bank' => 'بنك الشاطئ', 'last_four' => '9921']);
        $this->fact($e, 'director', ['name' => 'هند المديرة', 'term_ends_on' => '2027-03-20']);
        $this->fact($e, 'has_none_private', ['what' => 'beneficial_owner']);
        $this->fact($e, 'branch', ['label' => 'فرعُ السالمية', 'country' => 'KW']);
        $reader = $this->person();
        foreach ([[], ['tab' => 'log'], ['on' => '2026-01-01']] as $q) {
            $page = $this->actingAs($reader)->get(route('law.entity', [$e->id] + $q))->assertOk();
            foreach (['سالم المالك', 'بنك الشاطئ', 'هند المديرة', 'مستفيد', 'حساب بنكي', 'الحسابات البنكية'] as $x) $page->assertDontSee($x);
            $page->assertSee('فرعُ السالمية');
        }
        $this->actingAs($reader)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertDontSee('هند المديرة');
        $this->actingAs($this->person(self::WRITE))->get(route('law.entity', $e->id))->assertOk()->assertSee('سالم المالك')->assertSee('بنك الشاطئ')->assertSee('هند المديرة');
    }

    public function test_the_absence_of_a_private_fact_is_not_told_either(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $reader = $this->person();
        $without = $this->actingAs($reader)->get(route('law.entity', $e->id))->assertOk()->getContent();
        $this->fact($e, 'shareholder', ['name' => 'سالم المالك', 'percentage' => '40']);
        $this->fact($e, 'director', ['name' => 'هند', 'term_ends_on' => '2027-03-20']);
        $with = $this->actingAs($reader)->get(route('law.entity', $e->id))->assertOk()->getContent();
        $body = fn (string $h) => preg_replace('/\s+/u', ' ', strip_tags((string) preg_replace('~^.*?<nav class="tabs" aria-label="أقسام ملف الكيان">(.*)</form>.*$~su', '$1', $h)));
        $this->assertSame($body($without), $body($with), 'الصفحةُ تقول لمن لا يحمل الإذنَ إن الخاصَّ كُتب أو لم يُكتب');
    }

    public function test_a_field_hidden_on_the_company_page_is_hidden_in_the_file(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->person(self::WRITE);
        $u->role->update(['field_rules' => ['companies' => ['regNo' => 'hide', 'founded' => 'hide']]]);
        $page = $this->actingAs($u->fresh())->get(route('law.entity', $e->id))->assertOk();
        $this->assertMaskedValueAbsent($page->getContent(), '448812');
        $page->assertDontSee('2019-05-01');
        $edit = $this->actingAs($u->fresh())->get(route('law.edit', $e->id))->assertOk();
        $this->assertMaskedValueAbsent($edit->getContent(), '448812');
        // ولا يمحوه بحفظٍ لا يراه، ولا يكتب فيه
        $this->actingAs($u->fresh())->post(route('law.act', $e->id), ['do' => 'save', 'how' => 'correct', 'reason' => 'خطأُ كتابة', 'place' => 'الشويخ', 'registration_no' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['448812', 'الشويخ'], [$e->fresh()->registration_no, $e->fresh()->place]);
    }

    public function test_reading_is_not_writing(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $reader = $this->person(['v' => 1, 'e' => 1, 'lawView' => 1, 'lawPrivate' => 1]);
        $this->actingAs($reader)->get(route('law.entity', $e->id))->assertOk()->assertDontSee(route('law.edit', $e->id))->assertDontSee('اكتب:');
        $this->actingAs($reader)->get(route('law.edit', $e->id))->assertForbidden();
        $this->actingAs($reader)->get(route('law.create'))->assertForbidden();
        $this->actingAs($reader)->post(route('law.act', $e->id), ['do' => 'save', 'name_ar' => 'اسمٌ آخر'])->assertForbidden();
        $this->actingAs($reader)->post(route('law.store'), ['name_ar' => 'كيان', 'country' => 'KW'])->assertForbidden();
        $this->actingAs($reader)->post(route('law.fact.save', ['of' => 'entity', 'id' => $e->id]), ['do' => 'new', 'key' => 'branch', 'value' => ['label' => 'x', 'country' => 'KW'], 'from' => '2026-01-01'])->assertForbidden();
        // ومن يكتب ولا يقرأ الخاصَّ لا يكتب فيه
        $writer = $this->person(['v' => 1, 'lawView' => 1, 'lawEdit' => 1]);
        $this->actingAs($writer)->get(route('law.fact', ['of' => 'entity', 'id' => $e->id, 'key' => 'shareholder']))->assertNotFound();
        $this->actingAs($writer)->post(route('law.fact.save', ['of' => 'entity', 'id' => $e->id]), ['do' => 'new', 'key' => 'shareholder', 'value' => ['name' => 'x', 'percentage' => '1'], 'from' => '2026-01-01'])->assertForbidden();
        $this->assertSame(0, $e->facts()->count());
    }

    public function test_who_edits_companies_through_approvals_does_not_write_around_them(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->person(self::WRITE + ['e' => 1]);
        $this->hubSetting('approval.rules', 'companies:e');
        if (! hub_needs_approval($u, 'companies', 'e')) $this->markTestIncomplete('قاعدةُ الموافقة لم تسرِ');
        $this->assertFalse(EntityScope::mayWrite($u, $e));
        $this->actingAs($u)->post(route('law.act', $e->id), ['do' => 'save', 'name_ar' => 'اسمٌ آخر'])->assertForbidden();
        $this->actingAs($u)->post(route('law.store'), ['name_ar' => 'كيان', 'country' => 'KW'])->assertForbidden();
    }

    public function test_an_entity_without_a_company_belongs_to_its_writer_until_its_company_opens_it(): void
    {
        $writer = $this->person(self::WRITE);
        $this->actingAs($writer)->post(route('law.store'), ['company' => $this->co->id, 'name_ar' => 'الواحة القابضة', 'country' => 'KW', 'registration_no' => '99123'])->assertRedirect();
        $e = \App\Models\LegalEntity::query()->where('registration_no', '99123')->sole();
        $colleague = $this->person(self::WRITE);
        $this->assertTrue(EntityScope::reaches($writer, (string) $e->id));
        $this->assertFalse(EntityScope::reaches($colleague, (string) $e->id), 'مسودةٌ لم تُربط تحقُّقاً لا يراها غيرُ كاتبها والمالك');
        $this->assertSame('proposed', $e->links()->sole()->state);

        // والزميلُ لا يصل ليتحقّق، فيتحقّق المالك. ثم يفتحه إذنُ الشركة وتنتهي منحةُ الكاتب
        $l = $e->links()->sole();
        $this->confirmed($this->owner)->post(route('law.act', $e->id), ['do' => 'verify', 'link' => $l->id, 'seen' => $this->seen($l)])->assertSessionHasNoErrors();
        $this->assertTrue(EntityScope::reaches($colleague, (string) $e->id));
        $this->assertSame(0, LegalEntityGrant::query()->whereNull('revoked_at')->count());
        $this->assertSame('active', $e->fresh()->status);
        $this->assertTrue(EntityScope::mayWrite($writer, $e));
        $writer->update(['companies' => [$this->sister->id]]);
        $this->assertFalse(EntityScope::reaches($writer->fresh(), (string) $e->id), 'لا يبقى الوصولُ لمن بدأ الملفَّ بعد أن يخرج من الشركة');
    }

    private function client(): \App\Models\User
    {
        $r = Role::create(['name' => 'عميل', 'scope' => 'client', 'flags' => [], 'matrix' => ['companies' => self::WRITE]]);
        $c = Client::create(['name' => 'عميلٌ خارجيّ']);

        return tap(\App\Models\User::create(['name' => 'من العميل', 'email' => 'c@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->co->id]]), fn ($u) => $u->forceFill(['clients' => [$c->id]])->save());
    }
}
