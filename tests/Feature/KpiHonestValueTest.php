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
            $this->assertSame(['value' => null, 'why' => KpiMath::MIXED], KpiMath::value($this->total('sum', $op, $b)), $op);
        }
        // مالٌ على عددٍ مبلغٌ بعملةٍ واحدة — لا يُمَسّ
        $this->assertSame(1000.0, hub_kpi_value($this->total('sum', 'ratio', ['agg' => 'count', 'module' => 'purchases'])));
    }

    public function test_حقلٌ_فارغٌ_في_كلِّ_الصفوف_لا_قيمة_ولا_صفوفَ_أصلاً_صفر(): void
    {
        $this->seedCore();
        $this->assertSame(0.0, hub_kpi_value($this->total()), 'لا صفوفَ أصلاً: صفرٌ كما كان');
        $paid = ['a' => ['agg' => 'sum', 'module' => 'fin', 'col' => 'paid'], 'combine' => 'none'];
        $this->assertSame(0.0, hub_kpi_value($paid));
        $this->doc(5, 'د.ك');
        $this->doc(6, 'د.ك');
        $this->assertSame(['value' => null, 'why' => KpiMath::BLANK], KpiMath::value($paid));
        $this->doc(7, 'د.ك', ['paid' => 0]);
        $this->assertSame(0.0, hub_kpi_value($paid), 'صفرٌ مسجَّلٌ بيان');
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
        $this->assertSame('12,500 د.ك', KpiCentre::format(12500, KpiCentre::KIND_MONEY, 'د.ك'), 'ولا أصفارَ لا يحملها الرقم');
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
