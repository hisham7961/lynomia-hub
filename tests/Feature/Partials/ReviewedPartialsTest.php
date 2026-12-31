<?php

namespace Tests\Feature\Partials;

use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Support\Finance\MonthCards;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\Strategy\Flow\Collecting;
use App\Support\Insights\Strategy\Worth\Gauge;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\Commerce\VendorOrders;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** ما وجدته المراجعةُ المستقلّة في الصفوف الجزئية: كلُّ اختبارٍ سقط قبل إصلاحه */
class ReviewedPartialsTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-06-21 12:00:00');
    }

    private function kpi(): KpiDef
    {
        return KpiDef::create(['name' => 'مبيعات الشهر', 'unit' => 'د.ك', 'good' => 'up', 'target' => 2000, 'sort' => 1, 'active' => true, 'formula' => ['a' => ['agg' => 'figure', 'module' => 'fin', 'col' => MetricRegistry::INVOICED, 'st' => '', 'company' => (string) $this->co->id, 'span' => 'month'], 'combine' => 'none']]);
    }

    /** أيامُ «هذا الشهر» يومَ البدء غيرُ أيامه يومَ القياس: كان يقول هبوطاً ولم يتغيّر شيء */
    public function test_مؤشر_هذا_الشهر_لا_يُقاس_به_تحسين(): void
    {
        $k = $this->kpi();
        $this->assertNull(Gauge::find('kpi:' . $k->id, $this->co->id));
        $offers = Gauge::offers($this->owner, $this->co->id);
        $this->assertArrayNotHasKey('kpi:' . $k->id, $offers['kpi'] ?? []);
        $this->assertArrayHasKey('figure:' . MetricRegistry::INVOICED, $offers['figure']);
    }

    public function test_قاعدة_المؤشر_السابقة_لا_تسمي_شركة_لا_يراها_القارئ(): void
    {
        $k = $this->kpi();
        $b = $this->company('شركة باء');
        $this->actingAs($this->owner)->put(route('kpis.update', $k->id), ['name' => 'مبيعات', 'good' => 'up', 'target' => '2000', 'a_agg' => 'figure', 'a_fig' => MetricRegistry::INVOICED, 'a_company' => (string) $b->id, 'a_span' => 'month', 'combine' => 'none'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('شركة ألف', KpiCentre::rule($k->refresh(), $this->owner)['before'][0]['words']);
        $u = $this->reader([$b->id], ['fin' => ['v' => 1]], ['flags' => ['opsAnalytics' => 1, 'monitor' => 1]]);
        $this->actingAs($u)->get(route('kpis.index'))->assertOk()->assertSee('شركة أخرى')->assertDontSee('شركة ألف');
    }

    public function test_لا_رابط_الى_مبيعات_اطفئت(): void
    {
        $k = $this->kpi();
        $this->assertNotNull(KpiCentre::rule($k, $this->owner)['sources'][0]['url']);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertNull(KpiCentre::rule($k, $this->owner)['sources'][0]['url']);
    }

    public function test_قناة_شركة_لا_تبقى_حين_تُختار_غيرها(): void
    {
        $this->synced($this->src, '2026-06-21 06:00:00');
        $b = $this->company('شركة باء');
        $sb = $this->source($b, 'KWD');
        $this->synced($sb, '2026-06-21 06:00:00');
        $this->order('2026-06-05', [[1, '15']], ['website_odoo_id' => 4, 'website_name' => 'متجر الكويت']);
        $this->order('2026-06-05', [[1, '700']], ['website_odoo_id' => 6, 'website_name' => 'متجر باء'], $sb);
        $key = "w:{$this->src->connection_id}:4";
        $this->actingAs($this->owner)->get(route('companysales.index', ['company' => $this->co->id, 'within' => $key]))->assertOk()->assertSee('وحدها');
        $r = $this->get(route('companysales.index', ['company' => $b->id, 'within' => $key]))->assertOk()->assertDontSee('وحدها');
        $this->assertSame('700.000', $r->viewData('a')['current']);
    }

    public function test_امر_الشراء_المقفل_يُعد_متاخرا(): void
    {
        $this->supplied(null, '2026-06-21 06:00:00');
        $this->customer(501, 'مصنع');
        $this->purchase('2026-05-01', '2026-05-10', [[1, '10', '0']], ['partner_odoo_id' => 501, 'amount_untaxed' => '60', 'state' => 'done']);
        $r = VendorOrders::read($this->owner, $this->co->id);
        $this->assertSame(['60.000', 1], [$r['total'], $r['late']]);
    }

    /** المتأخّرُ لا تُنقصه دفعةٌ لم تُطابَق والمجموعُ تُنقصه: لا يُقال إنّ الأكبرَ من الأصغر */
    public function test_ما_دُفع_ولم_يُطابق_يُقال_بجانب_المتاخر(): void
    {
        $this->booksOn(null, null, '2026-06-21 06:00:00');
        $this->account(12, '1200', 'عملاء', 'asset_receivable');
        $this->account(1, '1000', 'بنك', 'asset_cash');
        $this->account(40, '4000', 'مبيعات', 'income');
        $this->entry('2026-05-10', [[12, '300', '0', ['due_day' => '2026-05-15', 'partner_odoo_id' => 7]], [40, '0', '300']], ['move_type' => 'out_invoice']);
        $this->entry('2026-06-10', [[1, '200', '0'], [12, '0', '200', ['partner_odoo_id' => 7]]]);
        $c = Collecting::of($this->owner, $this->co->id);
        $this->assertSame(['100.000', '300.000'], [$c['open'], $c['overdue']]);
        $this->assertSame('200.000', ltrim((string) $c['unapplied'], '-'));
        CompanyFeatures::set($this->owner, \App\Support\Insights\Strategy\SectionAccess::VALUE, $this->co->id, true, 'تجربة');
        $this->actingAs($this->owner)->get(route('processes.index', ['company' => $this->co->id]))->assertOk()->assertSee('قبل خصم ما دُفع ولم يُطابَق')->assertDontSee('تأخّر منها');
    }

    public function test_رصيد_حساب_الضريبة_لمن_يرى_النقد_وحده(): void
    {
        $this->booksOn(null, null, '2026-06-21 06:00:00');
        $this->account(12, '1200', 'عملاء', 'asset_receivable');
        $this->account(40, '4000', 'مبيعات', 'income');
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        $this->entry('2026-05-02', [[12, '105', '0'], [40, '0', '100'], [70, '0', '5', ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أ']]], ['move_type' => 'out_invoice', 'move_name' => 'INV/1']);
        CompanyFeatures::set($this->owner, RecordedTax::FEATURE, $this->co->id, true, 'تجربة');
        $left = fn ($u) => array_values(array_filter(Statements::of(Books::for($u, $this->co->id), RecordedTax::SHEET, DateRange::of('2026-05-01', '2026-05-31'))['lines'], fn ($l) => str_contains($l['key'], 'left')));
        $this->assertSame('5.000', collect($left($this->owner))->firstWhere('key', 'total:left')['amounts']['amount']);
        $none = $left($this->reader([$this->co->id], self::booksMatrix(cash: false)));
        $this->assertCount(1, $none);
        $this->assertSame([], $none[0]['amounts']);
        $this->assertStringContainsString('محجوب', $none[0]['label']);
    }

    public function test_مستند_بتاريخ_قادم_ليس_من_هذا_الشهر(): void
    {
        foreach ([['2026-06-05', 100], ['2026-06-30', 7], ['2026-07-10', 50]] as [$d, $t]) FinDocument::create(['doc_no' => 'DOC-' . $t, 'kind' => 'فاتورة مبيعات', 'total' => $t, 'date' => $d, 'state' => 'مرسلة', 'company_id' => $this->co->id]);
        $r = $this->actingAs($this->owner)->get(route('reports.finance'))->assertOk();
        $this->assertEquals(107, $r->viewData('cards')['billed']);
        $this->assertEquals(107, MonthCards::narrow(FinDocument::query(), 'billed')->sum('total'));
        // والبحثُ داخل القائمة يبقى فيها
        $this->get(route('m.index', ['fin', 'month' => 'billed']))->assertOk()->assertSee('<input type="hidden" name="month" value="billed">', false)->assertDontSee('DOC-50');
    }
}
