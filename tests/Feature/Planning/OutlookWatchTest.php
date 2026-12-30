<?php

namespace Tests\Feature\Planning;

use App\Models\Budget;
use App\Models\PlanningCashFloor;
use App\Models\Task;
use App\Support\Insights\Planning\BudgetWatch;
use App\Support\Insights\Planning\CashFollowUp;
use App\Support\Insights\Planning\CashWatch;
use App\Support\Insights\Planning\Outlook;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;

class OutlookWatchTest extends PlanningCase
{
    use Story;

    private function floor(string $v): void
    {
        PlanningCashFloor::updateOrCreate(['company_id' => $this->co->id], ['amount' => $v, 'currency' => 'KWD', 'set_by' => $this->owner->id]);
    }

    private function alerts(string $domain): \Illuminate\Support\Collection
    {
        return DB::table('alert_instances')->where('domain', $domain)->orderBy('id')->get();
    }

    public function test_one_alert_one_task_and_it_closes_when_the_cash_suffices(): void
    {
        $this->story('5000');   // النقدُ بعد ثلاثين شهراً يفوق 12 ألفاً
        [$sees, $blind] = [$this->planner(), $this->planner(matrix: array_diff_key(self::fullMatrix(), ['payroll' => 1]))];
        $w = new CashWatch();
        $this->assertSame(['unknown', 0], [$w->check($this->co->id)['outcome'], $this->alerts('cash_ahead')->count()], 'لا مسيّرَ رواتبٍ: لا يُقال إن النقدَ يكفي');
        $this->payrollRun('2026-08', '2026-08-28', '50', 'مدفوع');
        $this->assertSame(['ok', 0], [$w->check($this->co->id)['outcome'], $this->alerts('cash_ahead')->count()]);
        $this->floor('900000');
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $a = $this->alerts('cash_ahead');
        $this->assertCount(1, $a);
        $this->assertStringContainsString('في الأسبوع 1', $a[0]->title);
        $this->assertDoesNotMatchRegularExpression('/900|\d{4,}\.\d/', $a[0]->title . $a[0]->body, 'لا مبلغ');
        $told = DB::table('notifications_hub')->where('kind', 'alert')->where('text', 'like', '%يُتوقع أن ينزل نقدُ%')->pluck('user_id')->map('strval')->all();
        $this->assertContains((string) $sees->id, $told);
        $this->assertNotContains((string) $blind->id, $told);
        $this->assertSame([1, 0], [AlertFindings::visible(DB::table('alert_instances')->where('domain', 'cash_ahead'), $sees)->count(), AlertFindings::visible(DB::table('alert_instances')->where('domain', 'cash_ahead'), $blind)->count()]);

        // المهمّةُ بقرار إنسان، ومرّةً واحدة
        $this->assertSame(0, Task::count());
        $f = new CashFollowUp();
        $this->assertNotNull($f->state($sees, $this->co->id)['proposal']);
        $this->assertFalse($f->state($blind, $this->co->id)['can_decide']);
        $go = fn ($u) => $this->actingAs($u)->post(route('companyoutlook.followup', ['of' => 'cash']), ['company' => $this->co->id]);
        $go($blind)->assertSessionHas('err');
        $go($sees)->assertRedirect();
        $go($sees)->assertRedirect();
        $this->assertSame(1, Task::count());
        $this->assertDoesNotMatchRegularExpression('/\d{3}\.\d{3}/', Task::first()->title . Task::first()->notes);

        $this->floor('100');
        $w->check($this->co->id);
        $this->assertSame('resolved', $this->alerts('cash_ahead')[0]->status);
    }

    public function test_a_book_that_stopped_neither_raises_nor_settles_and_switching_off_closes(): void
    {
        $this->story('5000');
        $this->floor('900000');
        $w = new CashWatch();
        $w->check($this->co->id);
        $this->travel(3)->days();
        $this->floor('1');
        $this->assertSame('unknown', $w->check($this->co->id)['outcome']);
        $this->assertNotSame('resolved', $this->alerts('cash_ahead')[0]->status);
        CompanyFeatures::set($this->owner, Outlook::FORECAST, $this->co->id, false, 'إطفاء');
        $this->artisan('hub:outlook-watch')->assertSuccessful();
        $this->assertSame('resolved', $this->alerts('cash_ahead')[0]->status);
    }

    public function test_an_expense_budget_is_alerted_when_it_will_be_passed_by_the_threshold(): void
    {
        $this->story('5000');   // 100 في الشهر، فالسنةُ 1200
        $w = new BudgetWatch();
        $plan = function (string $month) {
            $v = BudgetPlan::save($this->owner, $this->co->id, Basis::EXPENSE, '2026-01', 'KWD', array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => $month]), null);
            $b = Budget::findOrFail($v->budget_id);
            BudgetPlan::submit($this->owner, $b);
            BudgetPlan::approve($this->owner, $b, BudgetPlan::fingerprint($b, BudgetPlan::open($b)));

            return $b;
        };
        $b = $plan('98');   // 1200 على 1176: 2% دون العتبة
        $this->assertSame(['ok', 0], [$w->check($this->co->id)['outcome'], $this->alerts('budget_ahead')->count()]);
        $b->delete();
        $b = $plan('90');   // 1200 على 1080: 11%
        $w->check($this->co->id);
        $this->assertStringContainsString('يُتوقع أن يتجاوز', $this->alerts('budget_ahead')[0]->title);
        $b->delete();
        $b = $plan('60');   // ما صُرف 800 على 720
        $w->check($this->co->id);
        $this->assertCount(1, $a = $this->alerts('budget_ahead'));
        $this->assertStringContainsString('تجاوز مصروفُ', $a[0]->title);
        $noBudgets = $this->planner(matrix: array_diff_key(self::fullMatrix(), ['budgets' => 1]));
        $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances')->where('domain', 'budget_ahead'), $noBudgets)->count());
        $b->delete();
        $w->check($this->co->id);
        $this->assertSame('resolved', $this->alerts('budget_ahead')[0]->status);
    }
}
