<?php

namespace Tests\Feature;

use App\Support\Reports\Charts\DayGrid;
use App\Support\Reports\Charts\Gaps;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** **الرسمُ لا يكذب بصمته** (F-008 · F-011 · F-014): الفترةُ بلا رقمٍ مخطَّطةٌ لا صفر، والرسمُ بلا رقمٍ واحدٍ يقول ذلك */
class ChartStatesTest extends TestCase
{
    private function chart(array $data, array $more = []): string
    {
        return (string) $this->view('lds.chart', ['labels' => array_keys($data), 'series' => [['name' => 'دخل', 'data' => $data]]] + $more);
    }

    public function test_بلا_رقمٍ_واحدٍ_يُقال_ذلك_ولا_يُرسم_إطارٌ_فارغ(): void
    {
        foreach ([[], [null, null]] as $none) {
            $html = $this->chart($none);
            $this->assertStringContainsString('لا قياسَ في هذه الفترة بعد', $html);
            $this->assertStringNotContainsString('<figure', $html);
        }
        $this->assertStringContainsString('لم يُربط المصدر', $this->chart([null], ['empty' => 'لم يُربط المصدر']));
        $this->assertStringContainsString('<figure', $this->chart([0, 0]), 'والأصفارُ قياسٌ يُرسم');
    }

    public function test_الفترةُ_الناقصةُ_تُسمّى_تحت_الرسم_بسببها(): void
    {
        $this->assertStringContainsString('المخطَّطُ بلا قياس، وليس صفراً: لم يُستورد', $this->chart([5, null], ['gap' => 'لم يُستورد']));
        $this->assertStringNotContainsString('بلا قياس', $this->chart([5, 0]));
    }

    /** الخطُّ لا يقفز فوق فترةٍ لم تُقَس: دالّةُ السكربت بعينها، حيث يوجد node */
    public function test_الخطُّ_ينقطع_عند_الفراغ(): void
    {
        $js = (string) file_get_contents(public_path('js/lds.js'));
        $this->assertSame(1, preg_match('/^  function runs\(.*$/m', $js, $runs), 'لا دالّةَ تقطّع الخطّ في السكربت');
        $this->assertStringNotContainsString("if (v != null) pts.push", $js, 'الخطُّ يصل ما قبل الفراغ بما بعده');
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') return;
        $out = shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($runs[0] . "\nconsole.log(JSON.stringify([runs([1,0,null,3,null,null,4,5]),runs([null]),runs([0])]))") . ' 2>&1');
        $this->assertSame('[[[0,1],[3],[6,7]],[],[[0]]]', trim((string) $out));
    }

    /** لقطةٌ يوميّةٌ فاتت: مكانُها محفوظٌ وفارغ، لا يومان متباعدان يُرسمان متجاورَين */
    public function test_لقطةٌ_فاتت_يبقى_مكانُها_فارغاً(): void
    {
        $points = fn (array $days) => array_map(fn ($day, $v) => ['at' => CarbonImmutable::parse($day), 'value' => $v], array_keys($days), array_values($days));
        $read = fn (array $p) => array_combine(array_map(fn ($x) => $x['at']->toDateString(), $p), array_column($p, 'value'));
        $this->assertSame(['2026-11-01' => 90.0, '2026-11-02' => 91.0, '2026-11-03' => null, '2026-11-04' => null, '2026-11-05' => 92.0],
            $read(Gaps::fill($points(['2026-11-01' => 90.0, '2026-11-02' => 91.0, '2026-11-05' => 92.0]))));
        // حزمُ ثلاثةِ أيّامٍ متساوية ليست ناقصة، وحزمةٌ فاتت منها فراغٌ واحد لا يومان
        $this->assertCount(3, Gaps::fill($points(['2026-11-01' => 1, '2026-11-04' => 2, '2026-11-07' => 3])));
        $this->assertSame(['2026-11-01' => 1, '2026-11-04' => 2, '2026-11-07' => null, '2026-11-10' => 3], $read(Gaps::fill($points(['2026-11-01' => 1, '2026-11-04' => 2, '2026-11-10' => 3]))));
        // وما لا خطوةَ له، أو له ساعات، أو يطول رسمُه، يُترك كما هو
        foreach ([['2026-11-01' => 1, '2026-11-03' => 2, '2026-11-06' => 3], ['2026-11-01 08:00' => 1, '2026-11-02 08:00' => 2, '2026-11-05 08:00' => 3], ['2026-01-01' => 1, '2026-01-02' => 2, '2026-11-01' => 3]] as $as) {
            $this->assertSame($p = $points($as), Gaps::fill($p));
        }
        $this->assertSame([], Gaps::fill([]));
        $html = (string) $this->view('partials.cc.trend', ['series' => $points(['2026-11-01' => 90.0, '2026-11-02' => 91.0, '2026-11-05' => 92.0]), 'unit' => '٪']);
        $this->assertStringContainsString('"data":[90,91,null,null,92]', $html);
        $this->assertStringContainsString('اتجاه 3 نقطة قياس', $html, 'والمقيسُ ثلاثةٌ لا خمسة');
    }

    public function test_يومٌ_بلا_بياناتٍ_غيرُ_يومِ_صفر(): void
    {
        // ٢٠٢٦-١٢-٠١ ثلاثاء
        $g = DayGrid::of(['2026-12-01' => '10', '2026-12-02' => '0', '2026-12-03' => null, '2026-12-05' => '-4'], '2026-12-01', '2026-12-06');
        $by = collect($g['weeks'])->pluck('days')->flatten(1)->filter()->keyBy('day');
        $this->assertSame(['over', 'none', 'unknown', 'unknown', 'under', 'unknown'], $by->pluck('look')->all(), 'واليومُ الغائبُ عن المقروء مجهولٌ لا صفر');
        $this->assertSame([3, 3, 1], [$g['known'], $g['unknown'], $g['zero']]);
        $this->assertSame([null, null], array_slice($g['weeks'][0]['days'], 0, 2), 'الأسبوعُ يبدأ الأحد، وما قبل الفترة خارجَها');
        $this->assertCount(2, $g['weeks']);
        $this->assertSame('2026-12-06', $g['weeks'][1]['days'][0]['day']);
    }

    /** متوسطُ يوم الأسبوع ممّا عُرف منه: خميسٌ لم يُستورد لا يهبط بمتوسط الخميس */
    public function test_أيُّ_أيّام_الأسبوع_يحمل_البيع(): void
    {
        $days = [];
        for ($d = CarbonImmutable::parse('2026-11-01', 'UTC'); $d->toDateString() <= '2026-11-28'; $d = $d->addDay()) $days[$d->toDateString()] = $d->dayOfWeek === 4 ? '300' : '100';
        $days['2026-11-26'] = null;     // خميس
        $days['2026-11-06'] = '0';      // جمعةٌ بلا بيع: تدخل المتوسط
        $g = DayGrid::of($days, '2026-11-01', '2026-11-28');
        $this->assertSame('الخميس', $g['weekdays'][$g['best']]['name']);
        $this->assertSame(['300.000000', 3, '100.00'], [$g['weekdays'][4]['average'], $g['weekdays'][4]['known'], $g['weekdays'][4]['width']]);
        $this->assertSame(['75.000000', 4, '25.00'], [$g['weekdays'][5]['average'], $g['weekdays'][5]['known'], $g['weekdays'][5]['width']]);
        $this->assertNull(DayGrid::of([], '2026-11-01', '2026-11-07')['best'], 'ولا يُقال يومٌ أكثرُ حين لا يُعرف شيء');
    }

    /** يومٌ عظيمٌ واحدٌ لا يحشر بقيّةَ الأيّام في أفتح درجة */
    public function test_الدرجاتُ_بأخماس_ما_في_الفترة(): void
    {
        $days = [];
        foreach (range(1, 10) as $i) $days[sprintf('2026-11-%02d', $i)] = (string) ($i === 10 ? 100000 : $i);
        $by = collect(DayGrid::of($days, '2026-11-01', '2026-11-10')['weeks'])->pluck('days')->flatten(1)->filter()->pluck('step', 'day');
        $this->assertSame([1, 1, 1, 2, 2, 3, 3, 4, 4, 5], $by->values()->all());
    }

    public function test_فترةٌ_مقلوبةٌ_أو_طويلةٌ_تُرفض(): void
    {
        foreach ([['2026-11-02', '2026-11-01'], ['2024-01-01', '2026-11-01']] as [$a, $b]) {
            try {
                DayGrid::of([], $a, $b);
                $this->fail("قُبلت {$a} ⇐ {$b}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_القالبُ_يكتب_المتوسطَ_والجدولَ_ولا_يعتمد_على_اللون(): void
    {
        $g = DayGrid::of(['2026-12-01' => '10', '2026-12-02' => '0', '2026-12-03' => null], '2026-12-01', '2026-12-03');
        $html = (string) $this->view('partials.charts.days', ['g' => $g, 'question' => 'في أيِّ يومٍ نبيع؟', 'cur' => 'د.ك', 'gap' => 'لم يُستورد',
            'money' => fn (?string $v) => \App\Support\Money\Money::group(\App\Support\Money\Money::of($v, 'KWD')->toString()), 'open' => fn (string $day) => $day === '2026-12-01' ? '/x?day=' . $day : null]);
        $this->assertStringContainsString('أكثرُ ما يُباع يومَ الثلاثاء', $html);
        $this->assertStringContainsString('2026-12-03: بلا بيانات', $html);
        $this->assertStringContainsString('بلا بيانات: لم يُستورد', $html);
        $table = substr($html, (int) strpos($html, '<details'));
        $this->assertStringContainsString('<a href="/x?day=2026-12-01"><bdi dir="ltr">10.000</bdi></a>', $table);
        $this->assertStringContainsString('<bdi dir="ltr">0.000</bdi>', $table);
        $this->assertStringContainsString('بلا بيانات</td>', $table);
        $this->assertStringContainsString('tabindex="-1"', $html, 'المربّعاتُ للعين: لا تقف عندها لوحةُ المفاتيح، ورابطُها في الجدول');
    }
}
