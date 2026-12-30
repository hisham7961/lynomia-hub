<?php

namespace Tests\Feature\Review4;

use App\Models\Setting;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\History;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Planning\Track;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Planning\PlanningCase;

/** مراجعةٌ مستقلّة للموازنة والتوقع: كلُّ اختبارٍ يصف المتوقَّع بحسابٍ على الورق، ويسقط على `merge4/planning` بعيبٍ قائم */
class PlanningBudgetDefectsTest extends PlanningCase
{
    use OnPaper;

    private function today(string $day, string $throughUtc): void
    {
        $this->travelTo(Carbon::parse($day, config('app.timezone')));
        $this->synced($this->src, $throughUtc, '2023-01-01');
    }

    private function sold(string $day, string $amount, array $x = []): void
    {
        $this->order($day, [[null, $amount]], $x + ['lines_subtotal' => $amount]);
    }

    public function test_شهرٌ_جارٍ_لا_يُعرف_ما_بيع_فيه_لا_يُحسب_صفراً_في_المتبقّي(): void
    {
        $this->sales(array_fill(0, 8, 1000));                                     // يناير إلى أغسطس: 8000
        $this->sold('2026-09-02', '5000', ['currency_code' => 'USD']);            // ولا سعرَ للدولار: ما بيع في سبتمبر مجهول
        $this->sold('2026-09-05', '400');
        $r = $this->reading($this->planned(self::twelve('1000')));
        $this->assertSame('8000.000', $r['so_far']['actual']);
        $this->assertNull($r['left'], 'قيل: بقي ' . ($r['left']['amount'] ?? '') . '، وحصل ' . ($r['left']['done'] ?? '') . '، والحقُّ أن ما بيع في سبتمبر (400 دينار و5000 دولار) لا يُعرف مجموعُه');
    }

    public function test_إيرادُ_التوصيل_لا_يُقال_إنه_من_السعر(): void
    {
        $this->item(1, 'صنف', true);
        $this->item(2, 'توصيل', false);
        foreach (range(1, 8) as $m) $this->order("2026-0{$m}-15", [[1, '1000', ['quantity' => '100']], [2, '200', ['quantity' => '1']]], ['lines_subtotal' => '1200']);
        $r = $this->reading($this->planned(self::twelve('1000', '100')));
        $this->assertSame(['1600.000', '800', '800'], [$r['so_far']['difference'], $r['parts']['units'] ?? '800', $r['parts']['planned_units'] ?? '800']);
        // بيعت القطعُ نفسُها بالسعر نفسِه (10)، والزيادةُ كلُّها توصيل
        $this->assertNotSame('1600.000', $r['parts']['price'] ?? null, 'سعرُ القطعة لم يتبدّل');
    }

    public function test_نسخةٌ_اعتُمدت_آخرَ_يومٍ_من_الشهر_لا_تُبدّل_ما_وُوزن_له_بلا_كلمة(): void
    {
        $this->sales(array_fill(0, 8, 1000));
        $this->sold('2026-09-05', '500');                                          // نصفُ ما وُوزن لسبتمبر
        $this->travelTo(Carbon::parse('2026-01-05 09:00', config('app.timezone')));
        $this->planned(self::twelve('1000'));
        $this->today('2026-09-30 22:00', '2026-09-29 20:59:59');
        $b = $this->planned(self::twelve('400'));                                  // ومضى من سبتمبر 29 يوماً
        $this->today('2026-10-02 09:00', '2026-10-01 20:59:59');
        $r = $this->reading($b);
        $this->assertSame('8500.000', $r['so_far']['actual']);
        $this->assertTrue($r['so_far']['plan'] === '9000.000' || str_contains(implode(' ', $r['notes']), '2026-09-30'),
            "سبتمبرُ قُصد له 1000 وحصل 500، ثم قيل إن موازنتَه حتى آخره {$r['so_far']['plan']} والفرقَ {$r['so_far']['pct']}%، بلا كلمةٍ عن التبديل");
    }

    public function test_ما_يلزم_كلَّ_شهرٍ_لا_يعدّ_يوماً_واحداً_شهراً(): void
    {
        $this->today('2026-11-30 09:00', '2026-11-29 20:59:59');
        foreach (range(1, 11) as $m) $this->sold(sprintf('2026-%02d-15', $m), '1000');
        $r = $this->reading($this->planned(self::twelve('1500')));                 // 18000 − 11000
        $this->assertSame('7000.000', $r['left']['amount']);
        // بقي يومٌ من نوفمبر وديسمبرُ كلُّه: 7000 ÷ (1 + 1/30) = 6774.194
        $this->assertTrue(BigDecimal::of($r['left']['monthly'])->isGreaterThan('6000'), "قيل {$r['left']['monthly']} في الشهر");
    }

    public function test_سنةٌ_ماليّةٌ_تبدأ_في_15_أبريل_لا_تعدّ_ما_قبله_أو_تقول(): void
    {
        Setting::updateOrCreate(['key' => 'books.year_start'], ['value' => '04-15']);
        Cache::forget('settings:all');
        foreach (['2026-04-05' => '700', '2026-04-20' => '300', '2026-05-15' => '1000'] as $d => $a) $this->sold($d, $a);
        $r = $this->reading($this->planned(self::twelve('1000', null, '2026-04'), Basis::SALES, '2026-04'), Basis::SALES, '2026-04');
        $this->assertTrue($r['left']['done'] === '1300.000' || preg_match('/(?<!\d)15(?!\d)/', implode(' ', $r['notes'])) === 1, "قيل حصل {$r['left']['done']}، ومنها 700 بيعت في السنة السابقة، ولا كلمةَ عن أن الشهرَ كلَّه داخل");
    }

    public function test_المدى_يسع_ما_يأتي_حين_تنمو_المبيعاتُ_نموّاً_ثابتاً(): void
    {
        $this->sales(array_map(fn (int $i) => (string) round(1000 * 1.03 ** $i, 3), range(0, 35)));   // 3% كلَّ شهرٍ ثلاثَ سنوات
        $truth = round(array_sum(array_map(fn (int $i) => 1000 * 1.03 ** $i, range(36, 39))), 3);      // والنموُّ على حاله: سبتمبر إلى ديسمبر 12125.4
        $m = Track::forCompany($this->co->id, Basis::SALES)->forecast(4)['months'][3];
        $this->assertGreaterThanOrEqual($truth, $m['sum_high']->toFloat(), "أعلى المدى {$m['sum_high']} والمتوقَّع {$m['sum']}");
    }

    public function test_لا_يُقال_لا_نصل_حتى_في_أعلى_المدى_لشركةٍ_ستتجاوز_موازنتَها(): void
    {
        $this->today('2026-01-10 09:00', '2026-01-09 20:59:59');
        $sold = fn (int $i) => 1000 * 1.05 ** $i;                                   // 5% كلَّ شهرٍ من يناير 2023
        foreach (range(0, 35) as $i) $this->sold(History::shift('2023-01', $i) . '-15', (string) round($sold($i), 3));
        $year = array_sum(array_map($sold, range(36, 47)));                          // وعلى النموّ نفسِه: 92189 في 2026
        $r = $this->reading($this->planned(self::twelve('6916')));                   // والموازنةُ 82992: ستتجاوزها بأحدَ عشرَ في المئة
        $this->assertNotSame('no', $r['year_end']['reach'], "الموازنةُ {$r['plan']}، وسيحصل " . round($year) . "، وقيل: لا نصل إليها حتى في أعلى المدى {$r['year_end']['high']}");
    }

    public function test_واحدٌ_ونصفٌ_بفاصلةٍ_ليست_خمسةَ_عشر(): void
    {
        foreach ([fn () => (string) Levers::from(['price' => '1,5'])->price, fn () => (string) BudgetPlan::number('1,5', 'المبلغ')] as $i => $read) {
            try {
                $this->assertSame('1.5', $read(), ['السعر في التجربة', 'مبلغُ الشهر في الموازنة'][$i]);
            } catch (\InvalidArgumentException|\Illuminate\Validation\ValidationException) {
                $this->addToAssertionCount(1);   // رُدّ، وهذا يكفي
            }
        }
        $this->assertSame('1500', (string) BudgetPlan::number('1,500', 'المبلغ'), 'والفاصلةُ للآلاف كما هي');
    }
}
