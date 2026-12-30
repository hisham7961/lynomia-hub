<?php

namespace Tests\Feature\Review3;

use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\KpiDef;
use App\Models\Purchase;
use App\Support\Finance\Currency;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\KpiMath;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** المراجعة المستقلّة لـv2.635.3 — حسابُ المؤشّر: عملاتٌ وفراغٌ وصفرٌ وقسمةٌ وثلاثُ خانات، بنموذجٍ مستقلٍّ يُحسب خارج الكود */
class MoneyKpiMathTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Currency::flush();
        $this->seedCore();
    }

    private function doc(float $total, ?string $cur, $paid = null, string $kind = 'فاتورة مبيعات'): FinDocument
    {
        static $n = 0;

        return FinDocument::create(['doc_no' => 'MK-' . ++$n, 'kind' => $kind, 'date' => now()->toDateString(), 'state' => 'مرسلة',
            'total' => $total, 'paid' => $paid, 'currency' => $cur]);
    }

    private function m(string $agg, string $col, string $module = 'fin'): array
    {
        return ['agg' => $agg, 'module' => $module, 'col' => $col, 'st' => ''];
    }

    /**
     * ثلاثُ فواتيرَ بـ٣٠٠٠ د.ك من باب النظام نفسِه ولم يُحصَّل منها فلس: نسبةُ التحصيل **صفر** وهدفُها ٩٠ فهي خارج الهدف.
     * و`paid` مقفولٌ في النموذج فيولد `NULL`، والنظامُ كلُّه يقرؤه صفراً (`COALESCE(paid,0)`).
     */
    public function test_لم_يُحصَّل_شيءٌ_فنسبةُ_التحصيل_صفرٌ_وخارج_الهدف(): void
    {
        foreach (range(1, 3) as $i) {
            $this->actingAs($this->owner)->post('/m/fin', ['no' => "PAY-$i", 'kind' => 'فاتورة مبيعات', 'date' => now()->toDateString(),
                'state' => 'مرسلة', 'amount' => '1000', 'total' => '1000', 'currency' => 'د.ك'])->assertSessionHasNoErrors();
        }
        $this->assertSame(3, DB::table('fin_documents')->count());
        KpiDef::create(['name' => 'نسبة التحصيل', 'unit' => '٪', 'good' => 'up', 'target' => 90, 'sort' => 1,
            'formula' => ['a' => $this->m('sum', 'paid'), 'combine' => 'ratio_pct', 'b' => $this->m('sum', 'total')]]);

        $row = KpiCentre::rows($this->owner)[0];
        $this->assertSame([0.0, 'off'], [$row['value'], $row['health']], 'السبب المعروض: ' . ($row['why'] ?? ''));
        $this->assertCount(1, KpiCentre::offTarget([$row]), 'مؤشّرٌ في أسوأ حالاته خرج من «خارج الهدف»');
    }

    /** ٤٥٠٫١٢٥ و٤٥٠٫٢٥٠ ⇒ المجموعُ ٩٠٠٫٣٧٥ والمتوسّطُ ٤٥٠٫١٨٧٥ ≈ ٤٥٠٫١٨٨: الراتبُ مالٌ وعمودُه بثلاث خانات، ومثالُ المدخل نفسُه */
    public function test_الراتبُ_لا_يضيع_فلسُه(): void
    {
        foreach ([450.125, 450.25] as $i => $s) Employee::create(['name' => "م$i", 'emp_no' => "E$i", 'status' => 'نشط', 'salary' => $s]);
        $this->assertSame([900.375, 450.188], [
            hub_kpi_value(['a' => $this->m('sum', 'salary', 'hr'), 'combine' => 'none']),
            hub_kpi_value(['a' => $this->m('avg', 'salary', 'hr'), 'combine' => 'none'])]);
    }

    /** أربعون حالةً عشوائيّةً ببذرةٍ ثابتة: النموذجُ المستقلُّ بالفلس الصحيح (أعدادٌ صحيحة) مقابلَ ما يقوله المحرّك */
    public function test_نموذجٌ_مستقلٌّ_بالفلس_يطابق_المحرّك(): void
    {
        mt_srand(635003);
        $names = [['د.ك', 'KWD', null, ''], ['دولار', 'USD', '$']];
        foreach (range(1, 40) as $round) {
            DB::table('fin_documents')->delete();
            DB::table('purchases')->delete();
            $rows = ['fin' => [], 'purchases' => []];
            foreach (range(1, mt_rand(1, 6)) as $i) {
                $mod = mt_rand(0, 2) ? 'fin' : 'purchases';
                $g = mt_rand(0, 9) < 8 ? 0 : 1;
                $fils = [0, null, mt_rand(-900000, 900000), mt_rand(1, 999), mt_rand(1000, 5000000)][mt_rand(0, 4)];
                $cur = $names[$g][mt_rand(0, count($names[$g]) - 1)];
                $rows[$mod][] = [$g, $fils];
                $v = $fils === null ? null : $fils / 1000;
                $mod === 'fin' ? DB::table('fin_documents')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'doc_no' => "R$round-$i", 'kind' => 'فاتورة مبيعات', 'total' => 0, 'paid' => $v, 'currency' => $cur])
                    : DB::table('purchases')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'doc_no' => "R$round-$i", 'amount' => $v, 'currency' => $cur, 'status' => 'معتمد']);
            }
            foreach (['sum', 'avg'] as $agg) {
                $side = function (string $mod) use ($rows, $agg): array {
                    // «المدفوعُ» فراغُه صفرٌ في المجموع وفي المتوسّط معاً (الاختبارُ الأوّل أعلاه): كان النموذجُ
                    // يجعله صفراً في المجموع ويُسقط صفَّه من المتوسّط، وهما قاعدتان لحقلٍ واحد
                    $set = $mod === 'fin' ? array_map(fn ($r) => [$r[0], $r[1] ?? 0], $rows[$mod]) : $rows[$mod];
                    $filled = array_values(array_filter($set, fn ($r) => $r[1] !== null));
                    $curs = array_values(array_unique(array_map(fn ($r) => $r[0], array_filter($filled, fn ($r) => $r[1] !== 0))));
                    if (count($curs) > 1) return [null, null];
                    if ($set === []) return [$agg === 'sum' ? 0.0 : null, null];
                    if ($filled === []) return [null, null];
                    $s = array_sum(array_column($filled, 1));

                    return [$agg === 'sum' ? $s / 1000 : $s / 1000 / count($filled), $curs[0] ?? null];
                };
                [$x, $cx] = $side('fin');
                [$y, $cy] = $side('purchases');
                $a = $this->m($agg, 'paid');          // `total` لا يقبل الفراغ، و`paid` يقبله
                $b = $this->m($agg, 'amount', 'purchases');
                $clash = $cx !== null && $cy !== null && $cx !== $cy;
                $want = ['none' => $x];
                foreach (['diff', 'sum', 'ratio', 'ratio_pct'] as $op) {
                    $want[$op] = $x === null || $y === null || $clash ? null : match ($op) {
                        'diff' => $x - $y, 'sum' => $x + $y,
                        'ratio' => abs($y) < 1e-9 ? null : $x / $y,
                        'ratio_pct' => abs($y) < 1e-9 ? null : $x / $y * 100,
                    };
                }
                foreach ($want as $op => $w) {
                    $got = hub_kpi_value(['a' => $a, 'combine' => $op, 'b' => $b]);
                    $tol = ['none' => 0.00056, 'diff' => 0.0011, 'sum' => 0.0011, 'ratio' => 0.0051 + abs((float) $w) * 0.02, 'ratio_pct' => 0.051 + abs((float) $w) * 0.02][$op];
                    $msg = "جولة $round · $agg · $op · " . json_encode($rows) . ' · المتوقع ' . json_encode($w) . ' والفعلي ' . json_encode($got);
                    $w === null ? $this->assertNull($got, $msg) : $this->assertTrue($got !== null && abs($got - $w) <= $tol, $msg);
                }
            }
        }
    }

    /** ما حُفظ من لقطاتٍ مخلوطةٍ قبل النسخة: مؤشّرٌ «لا يُحسب لأنّ عملاته مختلفة» ثم يُرسم تحته «من ١٥٠٠ إلى ٢٠٠٠» */
    public function test_لا_اتّجاهَ_من_لقطاتٍ_مخلوطةٍ_تحت_مؤشّرٍ_لا_يُحسب_لاختلاط_عملاته(): void
    {
        $this->doc(1000, 'د.ك');
        $this->doc(1000, 'دولار');
        $k = KpiDef::create(['name' => 'مجموع الفواتير', 'unit' => 'د.ك', 'good' => 'up', 'target' => 500, 'sort' => 1, 'formula' => ['a' => $this->m('sum', 'total'), 'combine' => 'none']]);
        // كما كتبها v2.635.2: ١٥٠٠ ثم ٢٠٠٠ (دينارٌ + دولار)
        hub_metric_put('kpis', $k->id, 'value', 1500, now()->subDays(2)->startOfDay());
        hub_metric_put('kpis', $k->id, 'value', 2000, now()->subDay()->startOfDay());

        $row = KpiCentre::rows($this->owner)[0];
        $this->assertSame([null, KpiMath::MIXED], [$row['value'], $row['why']]);
        $this->assertNull($row['trend']['delta'], 'الاتّجاه يقول +' . $row['trend']['delta'] . ' من لقطتين مخلوطتين، آخرُهما ' . $row['trend']['last']);
    }
}
