<?php

namespace Tests\Feature;

use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Models\Purchase;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\KpiMath;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * **مؤشّرٌ لا يُخلط فيه مالٌ بعملتين، ولا يُقرأ فراغُه صفراً، ولا تضيع خانتُه الثالثة.**
 *
 * و«لا قيمة» تُقال بسببها حيث يظهر المؤشّر، ولا تُنذر أحداً.
 */
class KpiHonestValueTest extends TestCase
{
    private function doc(float $total, ?string $cur, array $extra = []): void
    {
        FinDocument::create($extra + ['doc_no' => 'KH-' . strtoupper(substr(uniqid(), -7)), 'kind' => 'فاتورة مبيعات',
            'date' => now()->toDateString(), 'total' => $total, 'state' => 'مرسلة', 'currency' => $cur]);
    }

    private function total(string $agg = 'sum', string $combine = 'none', ?array $b = null): array
    {
        return ['a' => ['agg' => $agg, 'module' => 'fin', 'col' => 'total', 'st' => ''], 'combine' => $combine] + ($b ? ['b' => $b] : []);
    }

    private function kpi(array $formula, array $extra = []): KpiDef
    {
        return KpiDef::create($extra + ['name' => 'مجموع الفواتير', 'unit' => 'د.ك', 'good' => 'down', 'target' => 500, 'formula' => $formula, 'sort' => 1]);
    }

    public function test_عملتان_لا_قيمة_ومتوسّطُهما_كذلك(): void
    {
        $this->seedCore();
        $this->doc(1000, 'د.ك');
        $this->doc(1000, 'دولار');
        $this->assertNull(hub_kpi_value($this->total()));
        $this->assertNull(hub_kpi_value($this->total('avg')));
        $this->assertSame(KpiMath::MIXED, KpiMath::value($this->total())['why']);
        // والعدُّ لا عملةَ له
        $this->assertSame(2.0, hub_kpi_value(['a' => ['agg' => 'count', 'module' => 'fin'], 'combine' => 'none']));
    }

    public function test_الفارغُ_والاسمُ_العالميُّ_عملةٌ_واحدة_والصفرُ_لا_يُخالط(): void
    {
        $this->seedCore();
        $this->doc(10, 'د.ك');
        $this->doc(20, null);
        $this->doc(30.5, 'KWD');
        $this->doc(0, 'دولار');
        $this->assertSame(60.5, hub_kpi_value($this->total()));
    }

    public function test_مقياسان_كلٌّ_بعملةٍ_واحدةٍ_مختلفة_مخلوطٌ_كذلك(): void
    {
        $this->seedCore();
        $this->doc(1000, 'دولار');
        Purchase::create(['doc_no' => 'P-1', 'amount' => 400, 'currency' => 'KWD', 'status' => 'معتمد']);
        $b = ['agg' => 'sum', 'module' => 'purchases', 'col' => 'amount', 'st' => ''];
        foreach (['diff', 'sum', 'ratio', 'ratio_pct'] as $op) {
            $this->assertSame(['value' => null, 'why' => KpiMath::MIXED, 'cur' => null], KpiMath::value($this->total('sum', $op, $b)), $op);
        }
        // مالٌ على عددٍ مبلغٌ بعملةٍ واحدة — لا يُمَسّ
        $this->assertSame(1000.0, hub_kpi_value($this->total('sum', 'ratio', ['agg' => 'count', 'module' => 'purchases'])));
    }

    /**
     * كان مثالُه «المدفوع»، والمراجعةُ المستقلّة أثبتت أنّه أسوأُ مثال: النظامُ لا يكتب «المدفوع» إلا بدفعة، فثلاثُ
     * فواتيرَ لم يُحصَّل منها شيءٌ نسبةُ تحصيلها صفرٌ لا «لا تُحسب». فصار المثالُ مبلغَ الشراء، وللمدفوع اختبارُه أدناه.
     */
    public function test_حقلٌ_فارغٌ_في_كلِّ_الصفوف_لا_قيمة_ولا_صفوفَ_أصلاً_صفر(): void
    {
        $this->seedCore();
        $amount = ['a' => ['agg' => 'sum', 'module' => 'purchases', 'col' => 'amount'], 'combine' => 'none'];
        $this->assertSame(0.0, hub_kpi_value($amount), 'لا صفوفَ أصلاً: صفرٌ كما كان');
        Purchase::create(['doc_no' => 'P-1', 'amount' => null, 'currency' => 'د.ك', 'status' => 'معتمد']);
        Purchase::create(['doc_no' => 'P-2', 'amount' => null, 'currency' => 'د.ك', 'status' => 'معتمد']);
        $this->assertSame(['value' => null, 'why' => KpiMath::BLANK, 'cur' => null], KpiMath::value($amount));
        Purchase::create(['doc_no' => 'P-3', 'amount' => 0, 'currency' => 'د.ك', 'status' => 'معتمد']);
        $this->assertSame(0.0, hub_kpi_value($amount), 'صفرٌ مسجَّلٌ بيان');
    }

    public function test_المدفوعُ_الفارغُ_صفرٌ_في_المجموع_وفي_المتوسّط(): void
    {
        $this->seedCore();
        $of = fn (string $agg) => hub_kpi_value(['a' => ['agg' => $agg, 'module' => 'fin', 'col' => 'paid'], 'combine' => 'none']);
        $this->doc(5, 'د.ك');
        $this->doc(6, 'د.ك');
        $this->assertSame([0.0, 0.0], [$of('sum'), $of('avg')]);
        $this->doc(9, 'د.ك', ['paid' => 9]);
        $this->assertSame([9.0, 3.0], [$of('sum'), $of('avg')], 'فاتورتان لم يُدفع منهما شيء تدخلان المتوسّط');
    }

    public function test_المالُ_بثلاث_خاناتٍ_في_القيمة_وفي_العرض(): void
    {
        $this->seedCore();
        $this->doc(12.345, 'د.ك');
        $this->assertSame(12.345, hub_kpi_value($this->total()));
        $this->assertSame(12.345, hub_kpi_value($this->total('avg')));
        $this->assertSame(12.345, hub_kpi_value($this->total('sum', 'diff', ['agg' => 'sum', 'module' => 'purchases', 'col' => 'amount'])));

        $this->kpi($this->total(), ['target' => null]);
        $this->assertSame('12.345 د.ك', KpiCentre::rows($this->owner)[0]['shown']);
        $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertSee('12.345 د.ك');
        // قرارُ F-001: المبلغُ بمنازل عملته دائماً، فالدينارُ ثلاثٌ ولو كانت أصفاراً — كان يُقصّ هنا
        // فيُقرأ «12,500» في بطاقةٍ و«12,500.000» في كشفٍ وهما رقمٌ واحد
        $this->assertSame('12,500.000 د.ك', KpiCentre::format(12500, KpiCentre::KIND_MONEY, 'د.ك'));
        $this->assertSame('12,500.00 دولار', KpiCentre::format(12500, KpiCentre::KIND_MONEY, 'دولار'));
    }

    public function test_السببُ_يظهر_حيث_يظهر_المؤشّر_ولا_إنذارَ_كاذب(): void
    {
        $this->seedCore();
        $this->doc(1000, 'د.ك');
        $this->doc(1000, 'دولار');
        $k = $this->kpi($this->total());       // «الأقلّ أفضل» وهدفُه ٥٠٠: كان «خارج الهدف» بألفين لا عملةَ لهما

        $row = KpiCentre::rows($this->owner)[0];
        $this->assertSame(['nodata', KpiMath::MIXED, '—'], [$row['health'], $row['why'], $row['shown']]);
        $this->assertSame([], KpiCentre::offTarget([$row]));

        $this->actingAs($this->owner)->get('/kpis')->assertOk()->assertSee('لا تُحسب: ' . KpiMath::MIXED);
        $this->view('partials.widgets.kpis', ['data' => hub_kpis($this->owner)])->assertSee(KpiMath::MIXED)->assertSee('—');

        $this->assertSame(0, KpiCentre::snapshot(), 'كُتبت لقطةٌ لِما لا قيمةَ له');
        $this->artisan('hub:digest', ['--dry' => true])->doesntExpectOutputToContain('مجموع الفواتير')->assertExitCode(0);
        $this->artisan('hub:kpis-baseline', ['--all' => true]);
        $this->assertSame(500.0, (float) $k->fresh()->target);
    }

    public function test_استعلامٌ_واحدٌ_للمقياس_مهما_كثرت_الصفوف(): void
    {
        $this->seedCore();
        foreach (range(1, 8) as $i) $this->doc($i, $i % 2 ? 'د.ك' : null);
        hub_kpi_metric($this->total()['a']);   // تدفئةُ خريطة الأعمدة
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(36.0, hub_kpi_metric($this->total()['a']));
        $this->assertCount(1, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'fin_documents')));
    }
}
