<?php

namespace Tests\Feature\Law;

use App\Models\ComplianceItem;
use App\Models\Document;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Law\EntityPage;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/** ما لا نعرفه عن الكيان، وما يقترب موعدُه */
class GapsTest extends TestCase
{
    use LawFixture;

    private LegalEntity $e;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->e = $this->entity();
        $this->linked($this->e, $this->co);
        $this->u = $this->person(self::WRITE, null, ['matrix' => ['compliance' => ['v' => 1], 'files' => ['v' => 1]]]);
    }

    /** @return array<string, array{state: string, why: string}> */
    private function gaps(?User $u = null): array
    {
        return array_column(EntityPage::file($u ?? $this->u, $this->e->fresh(), today()->toDateString())['gaps'], null, 'key');
    }

    public function test_nothing_written_is_not_known_and_never_no(): void
    {
        $g = $this->gaps();
        foreach (['shareholder', 'share_capital', 'beneficial_owner', 'director', 'branch', 'bank_account', 'licence', 'fiscal_year'] as $k) $this->assertSame('unknown', $g[$k]['state'], $k);
        foreach (['form', 'currency', 'registration_no', 'formed_on'] as $k) $this->assertSame('ok', $g[$k]['state'], $k);
        // المخطَّطُ له يُسأل عن مالكه وشكله وعملته فقط
        $this->e->update(['kind' => 'planned', 'status' => 'draft', 'registration_no' => null, 'formed_on' => null, 'form' => null]);
        $g = $this->gaps();
        $this->assertEqualsCanonicalizing(['form', 'currency', 'shareholder'], array_keys($g));
        $this->assertSame('unknown', $g['form']['state']);
    }

    public function test_what_is_written_without_a_paper_or_a_second_person_still_needs_a_look(): void
    {
        $doc = Document::create(['name' => 'عقد', 'company_id' => $this->co->id]);
        $a = $this->fact($this->e, 'shareholder', ['name' => 'سالم', 'percentage' => '60']);
        $this->assertSame('short', $this->gaps()['shareholder']['state'], 'بعضُ الملكية غيرُ معروف');
        $this->fact($this->e, 'shareholder', ['name' => 'هند', 'percentage' => '40']);
        $this->assertSame('check', $this->gaps()['shareholder']['state']);
        $this->assertStringContainsString('كلُّها بلا وثيقة', $this->gaps()['shareholder']['why']);
        $this->e->facts()->toBase()->update(['source_module' => 'files', 'source_id' => $doc->id, 'provenance' => 'verified']);
        $this->assertSame(['ok', ''], [$this->gaps()['shareholder']['state'], $this->gaps()['shareholder']['why']]);
        // كلمةُ كاتبها تكفي فيما لا وثيقةَ له، والمصدرُ قولاً فيما يُنتظر مصدرُه
        $this->fact($this->e, 'has_none', ['what' => 'branch']);
        $this->fact($this->e, 'employee_count', ['count' => '12']);
        $g = $this->gaps();
        $this->assertSame(['ok', 'check'], [$g['branch']['state'], $g['employee_count']['state']]);
        $this->assertStringContainsString('2024-01-01', $g['branch']['why']);
        $this->assertNotNull($a);
    }

    public function test_an_activity_done_and_not_licensed_is_said(): void
    {
        $this->fact($this->e, 'actual_activity', ['label' => 'توصيل طعام', 'code' => '532']);
        $this->assertSame('check', $this->gaps()['actual_activity']['state'], 'لا رخصةَ في الملفِّ يُقارَن بها، فلا يُحكم');
        $this->fact($this->e, 'licensed_activity', ['label' => 'تجارة عامة', 'code' => '471']);
        $g = $this->gaps()['actual_activity'];
        $this->assertSame('short', $g['state']);
        $this->assertStringContainsString('رمزُه ليس في الأنشطة المرخَّصة', $g['why']);
        $this->fact($this->e, 'licensed_activity', ['label' => 'توصيل الطلبات', 'code' => '532']);
        $this->assertSame('check', $this->gaps()['actual_activity']['state']);
    }

    public function test_licences_and_dates_come_from_the_compliance_register(): void
    {
        $item = fn (array $a) => ComplianceItem::create($a + ['title' => 'رخصةُ المتجر', 'kind' => 'ترخيص تجاري', 'company_id' => $this->co->id, 'status' => 'ملتزم']);
        $item(['due' => '2027-03-01']);
        $item(['title' => 'إقرارُ الضريبة', 'kind' => 'ضريبة', 'due' => '2027-03-20']);
        $item(['title' => 'شهادةٌ بعيدة', 'kind' => 'أخرى', 'due' => '2028-03-20']);
        $item(['title' => 'أُعفيت', 'due' => '2020-01-01', 'status' => 'معفى']);
        $item(['title' => 'رخصةُ غيرها', 'company_id' => $this->off->id, 'due' => '2027-03-02']);
        $this->assertSame('short', $this->gaps()['licence']['state']);
        $this->fact($this->e, 'director', ['name' => 'هند', 'term_ends_on' => '2027-04-01']);
        $this->fact($this->e, 'director', ['name' => 'مريم', 'term_ends_on' => '2027-12-01']);
        $near = EntityPage::file($this->u, $this->e, today()->toDateString())['near'];
        $this->assertSame([['رخصةُ المتجر', -9, 'late'], ['إقرارُ الضريبة', 10, 'soon'], ['ولاية هند', 22, 'soon']], array_map(fn ($d) => [$d['title'], $d['days'], $d['state']], $near));
        $this->actingAs($this->u)->get(route('m.show', ['companies', $this->co->id]))->assertOk()->assertSee('إقرارُ الضريبة')->assertSee('ولاية هند');

        // من لا يقرأ السجلَّ لا يُقال له «لا موعد»، ولا تُحسب رخصتُه فيما ينقص
        $no = $this->person(self::WRITE);
        $this->assertArrayNotHasKey('licence', $this->gaps($no));
        $this->e->facts()->toBase()->delete();
        $this->actingAs($no)->get(route('law.entity', $this->e->id))->assertOk()->assertSee('ولا تظهر لحسابك مواعيدُ السجلات والرخص')->assertDontSee('إقرارُ الضريبة');
    }

    public function test_where_duties_are_judged_by_proof_the_file_says_the_same(): void
    {
        $c = ComplianceItem::create(['title' => 'رخصةُ المتجر', 'kind' => 'ترخيص تجاري', 'company_id' => $this->co->id, 'status' => 'ملتزم', 'due' => '2027-12-01']);
        $this->assertSame('ok', $this->gaps()['licence']['state']);
        // فُعِّل «الالتزام بدليله»: لا دليلَ لها، فلا يقول الملفُّ غيرَ ما يقوله سجلُّ الامتثال
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $this->co->id, true, 'تجربة');
        $g = $this->gaps()['licence'];
        $this->assertSame(['check', 'none'], [$g['state'], DutyBook::forReader($this->u, (string) $this->co->id)[0]['state']]);
        $this->assertNotNull($c);
    }

    public function test_a_hidden_field_of_the_register_is_not_read_here(): void
    {
        ComplianceItem::create(['title' => 'رخصةُ المتجر', 'kind' => 'ترخيص تجاري', 'company_id' => $this->co->id, 'status' => 'ملتزم', 'due' => '2027-03-01']);
        $this->u->role->update(['field_rules' => ['compliance' => ['due' => 'hide', 'title' => 'hide']]]);
        $u = $this->u->fresh();
        $this->assertSame('check', $this->gaps($u)['licence']['state']);
        $page = $this->actingAs($u)->get(route('law.entity', $this->e->id))->assertOk()->assertDontSee('رخصةُ المتجر')->assertDontSee('2027-03-01');
        $page->assertDontSee('9 أيّام');
    }
}
