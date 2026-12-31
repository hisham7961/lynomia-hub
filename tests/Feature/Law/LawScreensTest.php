<?php

namespace Tests\Feature\Law;

use App\Models\LegalEntityCompany;
use App\Support\Law\EntityDesk;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\LinkDesk;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ما تقوله القائمةُ واللوحُ والسجلّ، ولمن */
class LawScreensTest extends TestCase
{
    use LawFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    public function test_the_index_names_what_he_reads_and_the_companies_still_without_a_file(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->linked($e, $this->off);
        $both = [$this->co->id, $this->sister->id];
        $page = $this->actingAs($this->person(self::READ, $both))->get(route('law.index'))->assertOk();
        // الشركةُ المطفأةُ مربوطةٌ به ولا تظهر باسمها لمن لا يراها، والتي بلا كيانٍ تُذكر
        $page->assertSee('شركة الواحة للتجارة')->assertSee('متجرُ الواحة')->assertSee('شركةٌ لا تظهر لحسابك')->assertDontSee('مصنعُ التلّ');
        $page->assertSee('شركاتٌ لم يُكتب كيانُها')->assertSee('توصيلُ الواحة')->assertDontSee('ابدأ ملفَّ كيانها');
        $this->actingAs($this->person(self::WRITE, $both))->get(route('law.index'))->assertOk()->assertSee(route('law.create', ['company' => $this->sister->id]));
        // شركةٌ مفعَّلةٌ لا يراها لا تُذكر
        $this->actingAs($this->person(self::WRITE))->get(route('law.index'))->assertOk()->assertDontSee('توصيلُ الواحة');
    }

    public function test_the_company_page_says_where_its_file_stands(): void
    {
        $show = fn ($u) => $this->actingAs($u)->get(route('m.show', ['companies', $this->co->id]))->assertOk();
        [$reader, $writer] = [$this->person(), $this->person(self::WRITE)];
        $show($reader)->assertSee('لم يُكتب الشخصُ القانونيّ')->assertDontSee('ابدأ ملفَّ الكيان القانوني');
        $show($writer)->assertSee(route('law.create', ['company' => $this->co->id]));

        $e = EntityDesk::create($writer, ['name_ar' => 'الواحة القابضة', 'country' => 'KW'], $this->co);
        $show($reader)->assertSee('ينتظر من يتحقّق منه')->assertDontSee('الواحة القابضة')->assertDontSee((string) $e->id);
        $show($writer)->assertSee(route('law.entity', $e->id));

        $l = $e->links()->sole();
        $this->unasked(fn () => LinkDesk::verify($this->owner, $e, (string) $l->id, $this->seen($l)));
        // ما لا يُعرف يُعدّ لكلٍّ بما يقرؤه
        $this->assertStringContainsString('الواحة القابضة', $show($reader)->getContent());
        preg_match('/في ملفِّه (.+?) لا نعرفها/u', $show($reader)->getContent(), $a);
        preg_match('/في ملفِّه (.+?) لا نعرفها/u', $show($writer)->getContent(), $b);
        $this->assertNotSame([], $a);
        $this->assertNotSame($a[1], $b[1], 'عددُ ما لا يُعرف واحدٌ لمن يقرأ الخاصَّ ومن لا يقرؤه');
        // وصفحةُ شركةٍ أخرى لا تقول شيئاً من هذا
        $this->actingAs($writer->forceFill(['companies' => [$this->sister->id]]))->get(route('m.show', ['companies', $this->sister->id]))->assertOk()->assertDontSee('الواحة القابضة');
    }

    public function test_the_log_says_who_wrote_what_and_keeps_the_private_to_its_readers(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $w = $this->person(self::WRITE);
        $a = FactBook::record($w, $e, 'registered_address', ['address' => 'المرقاب'], ['from' => '2020-01-01']);
        FactBook::record($w, $e, 'registered_address', ['address' => 'القبلة'], ['from' => '2020-01-01'], (string) $a->id, true, 'العنوانُ في العقد غيرُه');
        FactBook::record($w, $e, 'director', ['name' => 'هند المديرة'], ['from' => '2020-01-01']);
        EntityDesk::update($w, $e, ['name_ar' => 'اسمٌ جديد'], '2027-01-01', null);
        $log = fn ($u) => $this->actingAs($u)->get(route('law.entity', [$e->id, 'tab' => 'log']))->assertOk();
        $log($w)->assertSee('المرقاب')->assertSee('العنوانُ في العقد غيرُه')->assertSee('هند المديرة')->assertSee('شركة الواحة للتجارة ذ.م.م')->assertSee($w->name);
        $log($this->person())->assertSee('المرقاب')->assertDontSee('هند المديرة');
        // وما حُجب عن الدور في صفحة الشركة لا يظهر في ما كان قبل التغيير
        $u = $this->person();
        $u->role->update(['field_rules' => ['companies' => ['regNo' => 'hide', 'nameAr' => 'hide']]]);
        $page = $log($u->fresh())->assertDontSee('شركة الواحة للتجارة ذ.م.م');
        $this->assertMaskedValueAbsent($page->getContent(), '448812');
    }

    public function test_what_is_audited_is_not_shown_on_the_company_page(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        FactBook::record($this->person(self::WRITE), $e, 'shareholder', ['name' => 'سالم المالك', 'percentage' => '100'], ['from' => '2020-01-01']);
        $row = DB::table('audits')->where('action', FactBook::AUDIT)->sole();
        $this->assertSame([null, (string) $this->co->id], [$row->module, $row->company_id]);
        $this->assertStringNotContainsString('سالم', json_encode($row, JSON_UNESCAPED_UNICODE), 'التدقيقُ يقول ما الذي كُتب، لا قيمتَه');
        $this->actingAs($this->person(['v' => 1]))->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertDontSee(FactBook::AUDIT)->assertDontSee('سالم');
    }

    public function test_a_link_to_a_company_not_seen_is_told_without_its_name(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $this->sister->id, 'created_by' => $this->owner->id]);
        $this->actingAs($this->person(self::WRITE))->get(route('law.entity', $e->id))->assertOk()->assertSee('ربطٌ بشركةٍ لا تظهر لحسابك')->assertDontSee('توصيلُ الواحة')->assertDontSee('هما واحد، تحقّقتُ منه');
    }
}
