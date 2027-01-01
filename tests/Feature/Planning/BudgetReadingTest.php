<?php

namespace Tests\Feature\Planning;

use App\Models\Budget;
use App\Models\Setting;
use App\Models\User;
use App\Support\Insights\Planning\Outlook;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\BudgetReading;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Planning\Track;
use App\Support\Metrics\Planning\Typed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** ما تقوله قراءةُ الموازنة حين لا يُعرف بعضُ ما تُقاس به، أو يتبدّل لتوّه. كلُّ رقمٍ محسوبٌ على الورق */
class BudgetReadingTest extends PlanningCase
{
    private function today(string $day, string $throughUtc): void
    {
        $this->travelTo(Carbon::parse($day, config('app.timezone')));
        $this->synced($this->src, $throughUtc, '2023-01-01');
        Cache::flush();
    }

    private function sold(string $day, string $amount, array $x = []): void
    {
        $this->order($day, [[null, $amount]], $x + ['lines_subtotal' => $amount]);
    }

    /** اعتمدها المالكُ وحدَه @param array<string, array<string, string>>|null $rows */
    private function planned(string $amount, string $basis = Basis::SALES, string $year = '2026-01', ?array $rows = null): Budget
    {
        $b = Budget::findOrFail(BudgetPlan::save($this->owner, $this->co->id, $basis, $year, 'KWD', $rows ?? array_fill_keys(BudgetPlan::months($year), ['amount' => $amount]), null)->budget_id);
        BudgetPlan::submit($this->owner, $b);
        BudgetPlan::approve($this->owner, $b->refresh(), BudgetPlan::fingerprint($b, BudgetPlan::open($b)));

        return $b->refresh();
    }

    /** @return array<string, mixed> */
    private function reading(Budget $b, string $year = '2026-01'): array
    {
        return BudgetReading::of(Track::forCompany($this->co->id, (string) $b->basis), $b, $year);
    }

    private function page(User $u, string $basis = Basis::SALES): string
    {
        $html = (string) $this->actingAs($u)->get(route('companyoutlook.index', ['company' => $this->co->id, 'basis' => $basis]))->assertOk()->getContent();

        return trim((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', substr($html, (int) strpos($html, 'id="reach"'))))));
    }

    /** ما بيع في سبتمبر بعضُه بعملةٍ لا سعرَ لها: يُقال إنه لا يُعرف، ولا يُطبع فراغٌ ولا صفر */
    public function test_a_running_month_that_cannot_be_summed_leaves_the_rest_of_the_year_unknown(): void
    {
        $this->sales(array_fill(0, 8, 1000), '400');
        $b = $this->planned('1000');
        $this->assertSame(['3600.000', '8400.000'], [$this->reading($b)['left']['amount'], $this->reading($b)['left']['done']]);
        $this->sold('2026-09-02', '5000', ['currency_code' => 'USD']);
        Cache::flush();
        $r = $this->reading($b);

        $this->assertSame(['8000.000', null, null], [$r['so_far']['actual'], $r['left'], $r['year_end']]);
        $this->assertSame(['current', null], [$r['months'][8]['state'], $r['months'][8]['actual']]);
        $this->assertStringContainsString('ما حصل في 2026-09 حتى الآن غيرُ معلوم: ينقصه سعرُ صرف', Outlook::verdict($r));
        $page = $this->page($this->owner);
        $this->assertStringContainsString('2026-09 لم يكتمل 1,000.000 غير معلوم', $page);
        $this->assertStringNotContainsString('المتبقّي', $page);
    }

    /** ما بيع في سبتمبر 2026 ليس من موازنة 2027 */
    public function test_next_years_budget_does_not_count_what_was_sold_this_month(): void
    {
        $this->sales(array_fill(0, 8, 1000), '400');
        $r = $this->reading($this->planned('1000', Basis::SALES, '2027-01'), '2027-01');
        $this->assertSame(['amount' => '12000.000', 'months' => 12, 'days' => 365, 'monthly' => '1000.000', 'done' => '0.000'], $r['left']);
    }

    /**
     * على الورق: بيعت القطعُ المنتظرةُ (800) بسعرها (10)، ومعها توصيلٌ بـ200 كلَّ شهر. فالزيادةُ 1600 كلُّها توصيل، ولا تعرف الموازنةُ كم يُنتظر
     * منه: لا يُقال إنها من السعر.
     */
    public function test_what_was_sold_without_pieces_is_not_called_a_price(): void
    {
        $this->item(1, 'صنف', true);
        $this->item(2, 'توصيل', false);
        foreach (range(1, 8) as $m) $this->order("2026-0{$m}-15", [[1, '1000', ['quantity' => '100']], [2, '150', ['quantity' => '1']], [null, '50']], ['lines_subtotal' => '1200']);
        $b = $this->planned('', rows: array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '1000', 'quantity' => '100']));
        $this->assertSame(['quantity' => '0.000', 'rest' => '1600.000', 'price' => null, 'other' => '1600.000', 'units' => '800', 'planned_units' => '800'], $this->reading($b)['parts']);
        $page = $this->page($this->owner);
        $this->assertStringContainsString('+1,600.000 من متوسط السعر وممّا بيع بلا قطع، كالتوصيل والخدمات، وهو 1,600.000', $page);
        $this->assertStringNotContainsString('السعرُ نفسُه أو مزيجُ الأصناف', $page);
    }

    /** نسخةٌ اعتُمدت وقد مضى من الشهر 29 يوماً تحكم الشهرَ كلَّه، فيُقال ما كان له قبلها ومتى تبدّل */
    public function test_a_month_whose_budget_changed_while_it_ran_says_what_it_was(): void
    {
        $this->sales(array_fill(0, 8, 1000), '500');
        $this->travelTo(Carbon::parse('2026-01-05 09:00', config('app.timezone')));
        $this->planned('1000');
        $this->today('2026-09-30 22:00', '2026-09-29 20:59:59');
        $b = $this->planned('400');
        $this->today('2026-10-02 09:00', '2026-10-01 20:59:59');
        $r = $this->reading($b);

        $this->assertSame(['8500.000', '8400.000'], [$r['so_far']['actual'], $r['so_far']['plan']]);
        $said = 'موازنةُ 2026-09 كانت 1,000.000 حتى اعتُمدت النسخةُ 2 يوم 2026-09-30. ويُقاس الشهرُ كلُّه بالجديدة.';
        $this->assertContains($said, $r['notes']);
        $this->assertCount(1, array_filter($r['notes'], fn (string $n) => str_starts_with($n, 'موازنةُ')), 'وما بعد سبتمبر لم يمضِ منه شيءٌ يومَ الاعتماد');
        $this->assertStringContainsString('موازنةُ 2026-09 كانت 1,000.000 حتى اعتُمدت النسخةُ 2 يوم 2026-09-30', $this->page($this->owner));
    }

    /** «في الشهر» بما بقي من الأيّام، وفي آخر شهرٍ من السنة يُقال ما يلزم في أيّامه لا في شهر */
    public function test_what_is_needed_counts_the_days_that_are_left(): void
    {
        foreach (range(1, 11) as $m) $this->sold(sprintf('2026-%02d-15', $m), '1000');
        $b = $this->planned('1500');   // 18000
        $this->today('2026-11-30 09:00', '2026-11-29 20:59:59');
        // بقي يومٌ من نوفمبر وديسمبرُ كلُّه: 7000 ÷ (1 + 1/30)
        $this->assertSame(['amount' => '7000.000', 'months' => 2, 'days' => 32, 'monthly' => '6774.194', 'done' => '11000.000'], $this->reading($b)['left']);
        foreach (range(0, 15) as $i) $this->sold(date('Y-m', strtotime("2024-09-01 +{$i} months")) . '-15', '1000');   // تاريخٌ يكفي للتوقع
        $this->today('2026-12-22 09:00', '2026-12-21 20:59:59');
        $this->assertSame(['amount' => '7000.000', 'months' => 1, 'days' => 10], array_intersect_key($this->reading($b)['left'], ['amount' => 1, 'months' => 1, 'days' => 1]));
        $page = $this->page($this->owner);
        $this->assertStringContainsString('المتبقّي 7,000.000 في 10 أيّام', $page);
        $this->assertStringContainsString('يلزم 7,000.000 د.ك في 10 أيّام لنبلغ الموازنة', $page);
    }

    public function test_a_year_that_starts_inside_a_month_says_what_it_counts(): void
    {
        Setting::updateOrCreate(['key' => 'books.year_start'], ['value' => '04-15']);
        Cache::flush();
        foreach (['2026-04-05' => '700', '2026-04-20' => '300', '2026-05-15' => '1000'] as $d => $a) $this->sold($d, $a);
        $r = $this->reading($this->planned('1000', Basis::SALES, '2026-04'), '2026-04');
        $this->assertSame('2000.000', $r['left']['done']);
        $this->assertContains('السنةُ الماليّةُ تبدأ في 2026-04-15، والموازنةُ بشهورٍ كاملة، فالمحسوبُ هنا من 2026-04-01.', $r['notes']);
    }

    /** الجوابُ القاطعُ بشرطه؛ وما حصل يزيد على ما قلناه كلَّ شهر، فيُقال مع «لا نصل» */
    public function test_a_no_is_conditional_and_says_when_the_actual_keeps_beating_us(): void
    {
        $this->sales([...array_fill(0, 24, 1000), 1050, 1103, 1158, 1216, 1276, 1340]);   // نموٌّ 5% بدأ في مارس
        $r = $this->reading($this->planned('1400'));
        $this->assertSame(['no', true], [$r['year_end']['reach'], $r['forecast']['lean']['more']]);
        $this->assertStringStartsWith('لا نصل إلى الموازنة إن بقي الحالُ كما كان، حتى في أعلى المدى. لكن زاد ما حصل على ما توقعناه في كلٍّ من آخر ' . $r['forecast']['lean']['months'] . ' أشهر', Outlook::verdict($r));
        $this->assertStringNotContainsString('لكن', Outlook::verdict(['forecast' => ['lean' => ['months' => 6, 'more' => false]]] + $r), 'وما يوافق الجوابَ لا يُقال معه «لكن»');
        $this->assertStringContainsString('فقد يزيد على أعلى المدى', implode(' ', $r['notes']));
    }

    /** هبط البيعُ إلى النصف في أغسطس: يُقال بكم خالف، والمدى يبلغ «إن بقي الحالُ عليه»، وفي النقد أيضاً */
    public function test_a_sudden_drop_is_said_in_the_budget_and_in_the_cash(): void
    {
        $this->story('5000');
        $this->bill('2026-08-25', '2026-08-25', '600', '2026-08-26', 7, false);
        $t = Track::forCompany($this->co->id, Basis::INCOME);
        $f = $t->forecast(4);
        $this->assertSame(['months' => 1, 'off' => '600'], ['months' => $f['turn']['months'], 'off' => (string) $f['turn']['off']->strippedOfTrailingZeros()]);
        $say = 'ما حصل في 2026-08 أكثرُ ممّا توقعناه بـ600.000 د.ك، وهو أكبرُ من كلِّ خطأٍ اعتدناه';
        $this->assertStringContainsString($say, implode(' ', $this->reading($this->planned('1000', Basis::INCOME))['notes']));
        $this->assertStringContainsString('في توقع الإيراد: ' . $say, implode(' ', CashAhead::forCompany($this->co->id)->run()['notes']));
    }

    public function test_a_comma_is_for_thousands_only(): void
    {
        foreach (['1,500' => '1500', '1,500,250.125' => '1500250.125', '١٬٥٠٠' => '1500', '1 500' => '1500', '1.5' => '1.5', '١٫٥' => '1.5', '−10' => '-10', '+5' => '5', '1500' => '1500'] as $written => $is) $this->assertSame($is, (string) Typed::number((string) $written), (string) $written);
        foreach (['1,5', '1,50', '12,34', '1,5000', ',500', '1,500,2', '1.2345', '', 'x', null, [], '1٫5٫1'] as $bad) $this->assertNull(Typed::number($bad), json_encode($bad, JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame(['5', '1500'], [(string) Levers::from(['price' => '5 %'])->price, (string) Levers::from(['expense' => '1,500'])->expense]);
        $this->expectExceptionMessage('كسرُه بنقطةٍ (1.5)');
        Levers::from(['price' => '1,5']);
    }
}
