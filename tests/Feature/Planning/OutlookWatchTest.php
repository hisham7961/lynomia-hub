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
        $t = Task::firstOrFail();
        $this->assertDoesNotMatchRegularExpression('/\d{3}\.\d{3}|\d{4}-\d{2}|ينزل|الحد|يضيق/u', json_encode($t->getAttributes()['title'] . $t->description . $t->notes, JSON_UNESCAPED_UNICODE), 'من تُسند إليه قد لا يرى رصيدَ البنوك');

        // والمهمّةُ لا تُفتح إلا حين يضيق النقد: فوجودُها على الشاشة خبرٌ عنه لمن حُجب عنه
        $page = route('companyoutlook.index', ['company' => $this->co->id]);
        $less = fn (string ...$no) => $this->planner(matrix: array_diff_key(self::fullMatrix(), array_flip($no)));
        foreach ([$blind, $less('banks'), $less('banks', 'tasks')] as $u) {
            $this->assertSame(['task' => null, 'taken' => false, 'proposal' => null, 'can_decide' => false, 'draft' => null], $f->state($u, $this->co->id));
            $this->actingAs($u)->get($page)->assertOk()->assertDontSee('المتابعةُ جارية');
        }
        $t->forceFill(['assignee_id' => $this->owner->id, 'created_by' => $this->owner->id])->save();
        $this->actingAs($sees)->get($page)->assertOk()->assertSee('المتابعةُ جارية');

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

    /** حدٌّ بعملةٍ غير عملة الدفتر لا يُقاس عليه، فلا يُقال إن النقدَ نزل عنه */
    public function test_a_floor_in_another_currency_is_not_the_line_that_was_crossed(): void
    {
        $this->story('5000');
        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '100', 'currency' => 'USD', 'set_by' => $this->owner->id]);
        $this->bill('2026-09-01', '2026-09-15', '900000', null, 501, true);
        (new CashWatch())->check($this->co->id);
        $this->assertStringContainsString('عن الصفر', $this->alerts('cash_ahead')[0]->title);
    }

    private function spending(string $month): Budget
    {
        $v = BudgetPlan::save($this->owner, $this->co->id, Basis::EXPENSE, '2026-01', 'KWD', array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => $month]), null);
        $b = Budget::findOrFail($v->budget_id);
        BudgetPlan::submit($this->owner, $b);
        BudgetPlan::approve($this->owner, $b, BudgetPlan::fingerprint($b, BudgetPlan::open($b)));

        return $b;
    }

    /** إغلاقُ موازنةٍ متجاوَزة لمن يملكه، ولا يُسكتها: يقول التنبيهُ والشاشةُ إنها أُغلقت ومن أغلقها ومتى */
    public function test_a_passed_budget_that_was_closed_is_told_with_who_closed_it(): void
    {
        $this->story('5000');
        $w = new BudgetWatch();
        $e = $this->planner(matrix: ['budgets' => ['v' => 1, 'e' => 1]] + self::fullMatrix());
        $e->forceFill(['name' => 'سالم المحاسب'])->save();
        $to = fn (Budget $b, string $status) => $this->actingAs($e)->post(route('m.status', ['budgets', $b->id]), ['status' => $status])->assertSuccessful();
        $open = fn () => $this->alerts('budget_ahead')->where('status', '<>', 'resolved')->values();
        $b = $this->spending('60');   // 720، وصُرف 800 حتى أغسطس
        $w->check($this->co->id);
        $this->assertStringContainsString('تجاوز مصروفُ', $open()[0]->title);
        $to($b, 'مغلقة');
        $w->check($this->co->id);
        $this->assertCount(1, $open());
        $this->assertStringContainsString('مغلقة، وما صُرف زاد عليها', $open()[0]->title);
        $say = 'أغلقها سالم المحاسب في 2026-09-10، وكان ما صُرف قد زاد عليها';
        $this->assertStringContainsString($say, $open()[0]->body);
        $this->assertDoesNotMatchRegularExpression('/720|800/', $open()[0]->title . $open()[0]->body, 'لا مبلغ');
        $this->assertContains((string) $this->owner->id, (array) json_decode($open()[0]->notified_to, true), 'ويُبلَّغ به وإن عرف التجاوزَ من قبل');

        $k = ['company' => $this->co->id, 'basis' => Basis::EXPENSE];
        foreach ([route('companyoutlook.index', $k), route('companyoutlook.budget', $k + ['year' => '2026-01'])] as $url) {
            $this->assertStringContainsString($say, strip_tags((string) $this->actingAs($this->owner)->get($url)->assertOk()->getContent()));
        }
        // أُغلقت قبل أن يتجاوزها المصروف، أو في شهر تجاوزها: لا يُقال إن من أغلقها أغلقها متجاوَزة
        foreach (['2026-03-05' => 'ثم زاد عليها ما صُرف في 2026-08', '2026-08-25' => 'وما صُرف زاد عليها في الشهر نفسِه'] as $day => $then) {
            DB::table('audits')->where('record_id', $b->id)->where('user_id', $e->id)->update(['created_at' => $day . ' 10:00:00']);
            $w->check($this->co->id);
            $this->assertStringContainsString("في {$day}، {$then}", $open()[0]->body);
        }
        $to($b, 'نشطة');
        $w->check($this->co->id);
        $this->assertSame([1, true], [$open()->count(), str_contains($open()[0]->title, 'تجاوز مصروفُ')]);
        $b->delete();

        // والمتوقَّعُ وحدَه: ما نُبّه عليه لا يُسكته الإغلاق، وما أُغلق قبل أيِّ تنبيهٍ لا يُنشئ تنبيهاً
        $w->check($this->co->id);
        $b = $this->spending('90');   // 1080، والمتوقَّعُ 1200
        $to($b, 'مغلقة');
        $w->check($this->co->id);
        $this->assertCount(0, $open());
        $to($b, 'نشطة');
        $w->check($this->co->id);
        $to($b, 'مغلقة');
        $w->check($this->co->id);
        $this->assertSame([1, true], [$open()->count(), str_contains($open()[0]->title, 'مغلقة، ويُتوقع أن يزيد عليها المصروف')]);
    }

    public function test_an_expense_budget_is_alerted_when_it_will_be_passed_by_the_threshold(): void
    {
        $this->story('5000');   // 100 في الشهر، فالسنةُ 1200
        $w = new BudgetWatch();
        $plan = $this->spending(...);
        $b = $plan('98');   // 1200 على 1176: 2% دون العتبة
        $this->assertSame(['ok', 0], [$w->check($this->co->id)['outcome'], $this->alerts('budget_ahead')->count()]);
        $b->delete();
        $b = $plan('90');   // 1200 على 1080: 11%
        $w->check($this->co->id);
        $this->assertStringContainsString('يُتوقع أن يتجاوز', $this->alerts('budget_ahead')[0]->title);
        $this->actingAs($this->owner)->get($this->alerts('budget_ahead')[0]->link ?? route('companyoutlook.index', ['company' => $this->co->id, 'basis' => Basis::EXPENSE]))->assertOk()
            // زيد الشرط: المدى من أخطاء ما مضى، فلا يُقال «حتى في أدناه» جزماً لمن قد يتبدّل حالُه
            ->assertSee('نتجاوز الموازنة إن بقي الحالُ كما كان، حتى في أدنى المدى')->assertSee('لا يزيد المصروفُ على')->assertDontSee('لنبلغ الموازنة');
        $this->assertStringContainsString('بـ5% أو أكثر', $this->alerts('budget_ahead')[0]->body);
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

        // بلا توقعٍ (القدرةُ مطفأة) يُحكم بما صُرف وحدَه: يُرفع متى جاوز، ويُغلق متى وسعته نسخةٌ بعدها
        CompanyFeatures::set($this->owner, Outlook::FORECAST, $this->co->id, false, 'إطفاء');
        $plan('60');
        $w->check($this->co->id);
        $this->assertNotSame('resolved', $this->alerts('budget_ahead')[0]->status);
        $plan('200');   // من سبتمبر: 480 و800 بعدها، والمصروفُ 800
        $this->assertSame('ok', $w->check($this->co->id)['outcome']);
        $this->assertSame('resolved', $this->alerts('budget_ahead')[0]->status);
    }
}
