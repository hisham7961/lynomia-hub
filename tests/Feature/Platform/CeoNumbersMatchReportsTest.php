<?php

namespace Tests\Feature\Platform;

use App\Models\FinDocument;
use App\Support\Finance\Currency;
use App\Support\Insights\CeoBoard;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRun;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** **لا رقمان لسؤالٍ واحد** (B-030): ما في لوحة CEO هو ما في التقرير المالي وشاشة المبيعات وتقريرها، للنطاق نفسِه */
class CeoNumbersMatchReportsTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-21 10:00:00');
        $this->bootMirror();
        $this->synced($this->src, '2026-06-21 06:00:00');
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function doc(string $kind, string $total, string $date, ?string $state = 'مدفوعة', array $x = []): FinDocument
    {
        static $n = 0;

        return FinDocument::create($x + ['doc_no' => 'D' . ++$n, 'kind' => $kind, 'total' => $total, 'paid' => 0, 'state' => $state, 'date' => $date, 'currency' => 'د.ك', 'company_id' => $this->co->id]);
    }

    public function test_رقمُ_اللوحة_هو_رقمُ_التقرير_المالي_لكلِّ_نطاق(): void
    {
        $other = $this->company('شركة باء');
        $this->rate('USD', 'د.ك', '0.307', '2026-01-01');
        $this->doc('فاتورة مبيعات', '1000.125', '2026-06-05');
        $this->doc('فاتورة مبيعات', '300', '2026-06-20', null);           // بلا حالةٍ مستندٌ قائم
        $this->doc('فاتورة مبيعات', '999', '2026-06-03', 'ملغاة');
        $this->doc('فاتورة مبيعات', '100', '2026-05-31', 'مرسلة', ['currency' => 'USD']);   // آخرُ الشهر وبعملةٍ أخرى
        $this->doc('فاتورة مشتريات', '200.5', '2026-06-02', 'مرسلة');
        $this->doc('فاتورة مشتريات', '50', '2026-02-28');
        $this->doc('فاتورة مبيعات', '777', '2026-06-01', 'مرسلة')->delete();
        $this->doc('فاتورة مبيعات', '5000', '2026-06-10', 'مدفوعة', ['company_id' => $other->id]);

        $seen = [];
        foreach ([null, $this->co->id, $other->id] as $only) {
            $as = fn () => $this->actingAs($this->owner)->withSession(['hub.company' => (string) $only]);
            $ceo = $as()->get(route('ceo'))->assertOk();
            $fin = $as()->get(route('reports.finance'))->assertOk();
            [$kpi, $cards] = [$ceo->viewData('kpi'), $fin->viewData('cards')];
            $this->assertSame([round($cards['inc'] - $cards['exp'], 6), round($cards['incY'] - $cards['expY'], 6)], [round($kpi['netM'], 6), round($kpi['netY'], 6)]);
            $this->assertEquals($fin->viewData('months'), $ceo->viewData('months'), 'الأشهرُ الستّةُ واحدةٌ في الموضعين');
            $this->assertSame($fin->viewData('currency'), $ceo->viewData('currency'));
            $seen[] = round($kpi['netM'], 3);
        }
        $this->assertSame([6099.625, 1099.625, 5000.0], $seen, 'والمبدّلُ يصفّي الاثنين');
    }

    public function test_بطاقةُ_المبيعات_هي_رقمُ_شاشتها_وتقريرِها(): void
    {
        $this->product(1, 'أجهزة قياس');
        $this->order('2026-06-05', [[1, '1234.567']]);
        $this->order('2026-05-05', [[1, '1000.001'], [1, '500']]);
        $this->invoice('2026-06-07', '900.125', [[1, '900.125']]);
        $this->actingAs($this->owner);

        [$row] = CeoBoard::sales($this->owner)['rows'];
        $this->assertSame([$this->co->name_ar, ['1234.567', '900.125']], [$row['name'], array_column($row['cards'], 'current')]);
        foreach ($row['cards'] as $c) {
            $this->assertSame($c['current'], $this->get($c['source_link'])->assertOk()->viewData('a')['current']);
            $report = ReportRun::open($this->owner, (string) array_search($c['metric'], ReportFilters::METRICS, true), ['company' => $this->co->id, 'period' => 'month']);
            $this->assertSame($c['current'], $report?->answer()['headline']['value'], $c['metric']);
        }
        $this->get(route('ceo'))->assertOk()->assertSeeInOrder(['المبيعات في أودو، من أول الشهر إلى أمس', $this->co->name_ar, 'المبيعات المؤكدة', '1,234.567', 'نقص', '-17.7', '1,500.001', 'صافي المبيعات المفوترة', '900.125']);
    }

    /** أوّلَ كلِّ شهرٍ «أمسِ» في شهرٍ آخر: فالفترةُ شهرٌ مضى كاملاً، ومقابلُه الذي قبله كاملاً، ويُقالان باسمهما */
    public function test_فترةُ_المبيعات_تُسمّى_باسمها_أوّلَ_الشهر_وأثناءَه(): void
    {
        $this->invoice('2026-05-10', '500', [[1, '500']]);
        $this->invoice('2026-06-15', '700', [[1, '700']]);
        foreach ([['2026-06-21', 'المبيعات في أودو، من أول الشهر إلى أمس', 'الشهر السابق للأيام نفسها:', ['2026-06-01', '2026-06-20'], ['2026-05-01', '2026-05-20']],
            ['2026-07-01', 'المبيعات في أودو، يونيو 2026 كاملاً', 'الشهر الذي قبله كاملاً:', ['2026-06-01', '2026-06-30'], ['2026-05-01', '2026-05-31']],
            ['2026-07-02', 'المبيعات في أودو، من أول الشهر إلى أمس', 'الشهر السابق للأيام نفسها:', ['2026-07-01', '2026-07-01'], ['2026-06-01', '2026-06-01']]] as [$day, $head, $before, $now, $was]) {
            $this->travelTo($day . ' 10:00:00');
            $this->synced($this->src, $day . ' 06:00:00');
            $page = $this->actingAs($this->owner)->get(route('ceo'))->assertOk()->assertSee($head)->assertSee($before);
            foreach ($page->viewData('sales')['rows'][0]['cards'] as $c) {
                $this->assertSame([$now, $was], [[$c['period']['from'], $c['period']['to']], [$c['comparison']['from'], $c['comparison']['to']]], $day . ' · ' . $c['metric']);
            }
        }
    }

    public function test_كلُّ_شركةٍ_بعملتها_ولا_جمعَ_وما_لم_يصل_يقول_سببَه(): void
    {
        $usd = $this->company('شركة الدولار');
        $src = $this->source($usd, 'USD');
        $this->synced($src, '2026-06-21 06:00:00');
        $this->order('2026-06-05', [[1, '80.25', ['currency_code' => 'USD']]], ['currency_code' => 'USD'], $src);
        $this->order('2026-06-05', [[1, '10']]);
        $this->company('شركةٌ بلا مصدر');
        $this->company('شركةٌ لم تُفعَّل', on: false);

        $rows = collect(CeoBoard::sales($this->owner)['rows'])->keyBy('name');
        $this->assertEqualsCanonicalizing(['شركة ألف', 'شركة الدولار', 'شركةٌ بلا مصدر'], $rows->keys()->all());
        $first = fn (string $n) => [$rows[$n]['cards'][0]['current'], $rows[$n]['cards'][0]['currency']];
        $this->assertSame([['10.000', 'KWD'], ['80.25', 'USD']], [$first('شركة ألف'), $first('شركة الدولار')]);
        $this->assertNull($rows['شركةٌ بلا مصدر']['cards'][0]['current']);
        $this->actingAs($this->owner)->get(route('ceo'))->assertOk()->assertSee('غير معلوم')->assertSee($rows['شركةٌ بلا مصدر']['cards'][0]['reason'])->assertDontSee('90.25');

        // المبدّلُ يصفّيها، ومن اختار شركةً غيرَ مربوطةٍ لا يرى أرقامَ غيرها
        $this->assertSame(['شركة الدولار'], array_column(CeoBoard::sales($this->owner, $usd->id)['rows'], 'name'));
        $this->assertSame([], CeoBoard::sales($this->owner, (string) \Illuminate\Support\Str::uuid())['rows']);
    }

    public function test_ما_زاد_على_أربع_شركاتٍ_يُقال_كم_هو(): void
    {
        foreach (['ب', 'ج', 'د', 'هـ', 'و'] as $n) $this->company('شركة ' . $n);
        $this->assertSame([4, 2], [count(($s = CeoBoard::sales($this->owner))['rows']), $s['more']]);
        $this->actingAs($this->owner)->get(route('ceo'))->assertOk()->assertSee('شركتان');
    }
}
