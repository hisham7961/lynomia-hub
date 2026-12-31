<?php

namespace Tests\Feature\Law;

use App\Models\Document;
use App\Support\Law\EntityDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactSource;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** ما لا يُفتح من بابٍ ثانٍ: المنحةُ، والحقلُ المحجوبُ في صفحة الشركة، والمصدرُ من سجلّاتٍ أخرى */
class DoorsTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    public function test_who_grants_reaches_the_entity_and_who_receives_holds_the_right(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        // يحمل إذنَ المنح، والكيانُ لشركةٍ ليست له
        $this->assertFalse(EntityScope::mayGrant($this->person(self::WRITE + ['lawGrant' => 1], [$this->sister->id]), $e));
        // ومن لا يحمل دورُه الخاصَّ ولا الكتابةَ لا تنفعه منحتُهما، فلا تُكتب
        $reader = $this->person(self::READ, [$this->off->id]);
        foreach (['private', 'write'] as $area) {
            try {
                GrantDesk::give($this->owner, $e, ['user' => (string) $reader->id, 'purpose' => 'مراجعةُ عقد التأسيس', 'areas' => [$area]]);
                $this->fail('مُنح ما لا يحمله دورُه: ' . $area);
            } catch (ValidationException $x) {
                $this->assertArrayHasKey('areas', $x->errors());
            }
        }
        $this->assertSame(0, $e->grants()->count());
    }

    public function test_a_grant_that_has_not_begun_opens_nothing(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $u = $this->person(self::READ, [$this->off->id]);
        GrantDesk::give($this->owner, $e, ['user' => (string) $u->id, 'purpose' => 'مراجعةُ عقد التأسيس', 'from' => '2027-03-12']);
        $this->assertSame([], EntityScope::ids($u));
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertForbidden();
        $this->travelTo('2027-03-12 08:00');
        $this->assertSame([(string) $e->id], EntityScope::ids($u));
    }

    public function test_a_field_hidden_on_the_company_page_is_not_told_by_the_comparison(): void
    {
        // الرقمُ وحدَه يختلف
        $e = $this->entity(['name_ar' => 'متجرُ الواحة', 'registration_no' => '448812']);
        $this->linked($e, $this->co);
        $this->co->update(['reg_no' => '771133']);
        $this->sister->update(['reg_no' => '662244']);
        LinkDesk::propose($this->owner, $e, (string) $this->sister->id);
        $u = $this->person(self::WRITE, [$this->co->id, $this->sister->id]);
        $see = fn () => $this->actingAs($u->fresh())->get(route('law.entity', $e->id))->assertOk()->getContent();
        foreach (['771133', '662244'] as $x) $this->assertStringContainsString($x, $see());
        $this->actingAs($u)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertSee('يختلف عمّا في هذه الصفحة');

        $u->role->update(['field_rules' => ['companies' => ['regNo' => 'hide']]]);
        foreach (['771133', '662244', '448812'] as $x) $this->assertMaskedValueAbsent($see(), $x);
        // ولا يُقال إن في المحجوب اختلافاً
        $this->actingAs($u->fresh())->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertSee(route('law.entity', $e->id))->assertDontSee('يختلف عمّا في هذه الصفحة');
    }

    public function test_a_source_belongs_to_the_companies_of_the_file_and_its_hidden_title_stays_hidden(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        // يقرأ الشركتين، والكيانُ لإحداهما
        $u = $this->person(self::WRITE, [$this->co->id, $this->sister->id], ['matrix' => ['files' => ['v' => 1]]]);
        $theirs = Document::create(['name' => 'ورقةُ الشركة الأخرى', 'company_id' => $this->sister->id]);
        $ours = Document::create(['name' => 'عقد التأسيس', 'company_id' => $this->co->id]);
        $this->actingAs($u);
        $this->assertSame(['files:' . $ours->id], array_keys(array_merge(...array_values(FactSource::options($u, $e)))));
        try {
            FactSource::read($u, $e, 'files:' . $theirs->id);
            $this->fail('مصدرٌ لشركةٍ ليست من شركات الكيان');
        } catch (ValidationException $x) {
            $this->assertArrayHasKey('source', $x->errors());
        }

        $f = $this->fact($e, 'branch', ['label' => 'فرعُ السالمية', 'country' => 'KW']);
        $f->update(['source_module' => 'files', 'source_id' => $ours->id]);
        $this->actingAs($u)->get(route('law.entity', $e->id))->assertOk()->assertSee('عقد التأسيس');
        $u->role->update(['field_rules' => ['files' => ['name' => 'hide']]]);
        $this->actingAs($u->fresh())->get(route('law.entity', $e->id))->assertOk()->assertDontSee('عقد التأسيس')->assertSee('مصدرُه سجلٌّ لا يظهر لحسابك');
        $this->assertSame([], FactSource::options($u->fresh(), $e));
    }

    public function test_a_registration_number_is_not_taken_by_a_later_change_either(): void
    {
        $this->entity();
        $other = $this->entity(['name_ar' => 'شركةٌ أخرى', 'registration_no' => '990011', 'status' => 'draft']);
        try {
            EntityDesk::update($this->owner, $other, ['registration_no' => '448812'], null, 'رقمٌ كُتب خطأً');
            $this->fail('رقمٌ واحدٌ لكيانين في الدولة نفسِها');
        } catch (ValidationException $x) {
            $this->assertArrayHasKey('registration_no', $x->errors());
        }
        $this->assertSame('990011', $other->fresh()->registration_no);
        // والمكانُ المنظِّمُ الآخرُ سجلٌّ آخر
        EntityDesk::update($this->owner, $other, ['registration_no' => '448812', 'place' => 'المنطقة الحرّة'], null, 'رقمٌ كُتب خطأً');
        $this->assertSame('448812', $other->fresh()->registration_no);
    }
}
