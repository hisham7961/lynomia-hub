<?php

namespace Tests\Feature\Partials;

use App\Models\FinDocument;
use App\Models\KeyResult;
use App\Models\KpiDef;
use App\Models\Objective;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Insights\FigureKpi;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\KpiMath;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** المؤشّرُ والنتيجةُ الرئيسيةُ يساويان تقريرَ المبيعات والدفاتر، ولا يقولان لأحدٍ رقمَ شركةٍ لا يراها */
class FigureKpiTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 23:59:30');
        $this->bootMirror();
        $this->invoice('2026-12-05', '1200.500', [[1, '1200.500']]);
        $this->invoice('2026-12-20', '99.250', [[1, '99.250']]);
        $this->invoice('2026-11-20', '700', [[1, '700']]);
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function side(array $x = []): array
    {
        return $x + ['agg' => 'figure', 'module' => 'fin', 'col' => MetricRegistry::INVOICED, 'st' => '', 'company' => (string) $this->co->id, 'span' => 'month'];
    }

    private function kpi(array $formula, array $x = []): KpiDef
    {
        return KpiDef::create($x + ['name' => 'مبيعات الشهر', 'unit' => 'د.ك', 'good' => 'up', 'target' => 2000, 'sort' => 1, 'active' => true, 'formula' => $formula]);
    }

    private function analyst(array $companies, array $matrix = ['fin' => ['v' => 1]], array $rules = []): User
    {
        return $this->reader($companies, $matrix, ['flags' => ['opsAnalytics' => 1, 'monitor' => 1], 'field_rules' => $rules]);
    }

    private function form(array $x = []): array
    {
        return $x + ['name' => 'مبيعات ألف', 'good' => 'up', 'target' => '2000', 'a_agg' => 'figure', 'a_fig' => MetricRegistry::INVOICED, 'a_company' => (string) $this->co->id, 'a_span' => 'month', 'combine' => 'none'];
    }

    public function test_المؤشر_يساوي_تقرير_المبيعات(): void
    {
        $r = FigureKpi::range('month');
        $report = SalesMetrics::compare($this->owner, new SalesQuestion(MetricRegistry::INVOICED, (string) $this->co->id, $r->from(), $r->to(), DateRange::PREVIOUS));
        $this->assertSame('1299.750', $report->current);

        $v = KpiMath::value(['a' => $this->side(), 'combine' => 'none'], $this->owner);
        $this->assertSame([1299.75, null, 'د.ك'], [$v['value'], $v['why'], $v['cur']]);
        $this->assertSame(1299.75, KpiMath::value(['a' => $this->side(), 'combine' => 'none'])['value'], 'لقطةُ المجدول غيرُ ما تعرضه الشاشة');
        $this->assertSame(700.0, KpiMath::value(['a' => $this->side(['span' => 'last_month']), 'combine' => 'none'], $this->owner)['value']);
        // نسبةُ الشهر إلى سابقه: 1299.75 / 700
        $this->assertSame(185.7, KpiMath::value(['a' => $this->side(), 'b' => $this->side(['span' => 'last_month']), 'combine' => 'ratio_pct'], $this->owner)['value']);
    }

    public function test_يُبنى_من_الشاشة_ويفتح_التقرير_نفسه(): void
    {
        $this->actingAs($this->owner)->get(route('kpis.index'))->assertOk()->assertSee('رقم من مبيعات الشركة أو دفاترها');
        $this->post(route('kpis.store'), $this->form())->assertSessionHasNoErrors();
        $k = KpiDef::query()->where('name', 'مبيعات ألف')->sole();
        $this->assertSame(['د.ك', 'شهري'], [$k->unit, $k->period]);
        $this->get(route('kpis.index', ['edit' => $k->id]))->assertOk()->assertSee('صافي المبيعات المفوترة لشركة «شركة ألف»، هذا الشهر')->assertSee('1,299.750');

        $url = KpiCentre::rule($k, $this->owner)['sources'][0]['url'];
        $this->get($url)->assertOk()->assertSee('1,299.750');
    }

    public function test_شركة_لا_يراها_لا_يقرأ_رقمها_ولا_اسمها_ولا_يبنيه(): void
    {
        $other = $this->company('شركة باء');
        $k = $this->kpi(['a' => $this->side(), 'combine' => 'none']);
        $u = $this->analyst([$other->id]);

        $v = KpiMath::value((array) $k->formula, $u);
        $this->assertSame([null, FigureKpi::HIDDEN], [$v['value'], $v['why']]);
        $html = $this->actingAs($u)->get(route('kpis.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('شركة ألف', $html);
        $this->assertStringNotContainsString('1,299.750', $html);
        $this->assertNull(KpiCentre::rule($k, $u)['sources'][0]['url']);
        $this->post(route('kpis.store'), $this->form())->assertStatus(422);
        $this->put(route('kpis.update', $k->id), $this->form(['a_company' => $other->id]))->assertStatus(422);
        $this->assertSame((string) $this->co->id, $k->fresh()->formula['a']['company']);
    }

    public function test_محجوب_عنه_الإجمالي_لا_يقرأ_الرقم(): void
    {
        $k = $this->kpi(['a' => $this->side(), 'combine' => 'none']);
        $this->assertNull(KpiMath::value((array) $k->formula, $this->analyst([], rules: ['fin' => ['total' => 'hide']]))['value']);
        // والدفاترُ بابُها أضيق: من يرى الفواتيرَ وحدَها لا يقرأ الربح
        $this->assertSame(FigureKpi::HIDDEN, KpiMath::value(['a' => $this->side(['col' => 'books.net']), 'combine' => 'none'], $this->analyst([]))['why']);
    }

    public function test_قدرة_مطفأة_تقول_سببها_ولا_تقول_صفرا(): void
    {
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $v = KpiMath::value(['a' => $this->side(), 'combine' => 'none'], $this->owner);
        $this->assertNull($v['value']);
        $this->assertNotEmpty($v['why']);
        $this->assertNotSame(FigureKpi::HIDDEN, $v['why']);
    }

    public function test_عملتان_لا_تجتمعان(): void
    {
        $other = $this->company('شركة الدولار');
        $s = $this->source($other, 'USD');
        $this->synced($s);
        $this->invoice('2026-12-10', '50', [[1, '50']], ['currency_code' => 'USD'], $s);
        $v = KpiMath::value(['a' => $this->side(), 'b' => $this->side(['company' => (string) $other->id]), 'combine' => 'sum'], $this->owner);
        $this->assertSame([null, KpiMath::MIXED], [$v['value'], $v['why']]);
    }

    public function test_النتيجة_الرئيسية_تتقدم_برقم_التقرير(): void
    {
        $k = $this->kpi(['a' => $this->side(), 'combine' => 'none']);
        $o = Objective::create(['title' => 'نمو', 'company_id' => $this->co->id, 'status' => 'نشط']);
        $kr = KeyResult::create(['title' => 'بيع ألفين', 'objective_id' => $o->id, 'source' => 'kpi', 'kpi_id' => $k->id, 'start_value' => 0, 'target_value' => 2000]);
        $this->assertSame(1299.75, hub_kr_read($kr));

        $other = $this->company('شركة باء');
        $kr->update(['company_id' => $other->id]);
        $this->assertNull(hub_kr_read($kr->fresh()), 'نتيجةُ شركةٍ أخذت مبيعاتِ غيرها');
    }

    public function test_تغيير_الفترة_وحدها_قاعدة_جديدة(): void
    {
        $this->assertFalse(KpiMath::same(['a' => $this->side()], ['a' => $this->side(['span' => 'year'])]));
    }

    public function test_التقرير_المالي_يفصل_المفوتر_عن_المقبوض(): void
    {
        foreach ([['فاتورة مبيعات', 800], ['دفعة واردة', 300], ['فاتورة مشتريات', 120], ['دفعة صادرة', 45]] as [$kind, $total]) {
            FinDocument::create(['doc_no' => 'B24-' . $total, 'kind' => $kind, 'total' => $total, 'date' => '2026-12-10', 'state' => 'مرسلة', 'currency' => 'د.ك']);
        }
        $r = $this->actingAs($this->owner)->get(route('reports.finance'))->assertOk();
        $this->assertSame([1100.0, 800.0, 300.0, 120.0, 45.0], array_map('floatval', array_map(fn ($k) => $r->viewData('cards')[$k], ['inc', 'billed', 'got', 'owed', 'sent'])));
        $r->assertSeeInOrder(['فواتير المبيعات هذا الشهر', '800.000', 'دفعات واردة هذا الشهر', '300.000'])->assertSee('تُحسب فيهما مرتين');
    }
}
