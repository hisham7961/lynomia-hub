<?php

namespace Tests\Feature\Workforce;

use App\Models\AiBudget;
use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Workforce\Costs;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** (C-008، C-003، C-063، E-007) كلفةُ كلِّ نداءٍ على مهمّته وجولته وصاحبها، وسقوفُ العمل في الحجز الذرّيّ نفسه، ومتى يُعاد */
class CostTest extends DigitalCase
{
    public function test_النداءُ_منسوبٌ_إلى_المهمة_والجولة_والموظف(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $e = AiUsageEvent::query()->where('run_id', $r->id)->sole();
        $this->assertSame([$r->task_id, $d->id, null], [$e->order_id, $e->deployment_id, $e->office_id]);
    }

    /** المحفظةُ والميزانيّاتُ عدّادٌ واحدٌ على النداء نفسه: ما في الدفتر هو ما التُزم به على كلٍّ منها */
    public function test_محفظتا_الجولة_والشهر_تلتزمان_بما_في_الدفتر(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $this->assertSame([485, 485], [(int) DB::table('ai_budget_periods')->where('budget_id', $r->id)->value('spent_micro'), (int) DB::table('ai_budget_periods')->where('budget_id', $d->id)->where('period_key', '2026-12')->value('spent_micro')]);
        $this->assertSame(0, (int) DB::table('ai_budget_periods')->whereIn('budget_id', [$r->id, $d->id])->sum('reserved_micro'));
    }

    public function test_سقفُ_المهمة_يمنع_النداءَ_ولا_يُدفع(): void
    {
        $r = Orders::place($this->lead, $this->hired(), ['title' => 'ماذا سينفد؟', 'cap' => '0.0001']);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        Runner::tick();
        $run = $this->run1($r['task']);
        $this->assertSame([[], 'blocked'], [$this->sent, $run->state]);
        $this->assertStringContainsString('حدّها', (string) $run->why);
        $b = AiBudget::query()->where('scope_type', 'order')->sole();
        $this->assertSame([(string) $r['task']->id, 100], [$b->scope_id, $b->limit_micro]);
        $this->assertStringNotContainsString('سينفد', $b->label);   // من يقرأ الميزانيّاتِ قد لا يرى المهمّة
    }

    public function test_سقفُ_المهمة_يُخفض_ولا_يُرفع_بإعادة_إسنادها(): void
    {
        $d = $this->hired();
        $t = Orders::place($this->lead, $d, ['title' => 'أ', 'cap' => '0.5'])['task'];
        $this->assertTrue(Orders::take($this->lead, (string) $t->id)['ok']);
        // سقفٌ أعلى من القائم يُردّ بسببه، ولا يُقال «تمّ» لما لم يقع
        foreach (['2' => [false, 500_000], '0.2' => [true, 200_000]] as $cap => [$ok, $left]) {
            $this->assertSame($ok, Orders::place($this->lead, $d, ['task' => (string) $t->id, 'cap' => (string) $cap])['ok']);
            $this->assertSame($left, AiBudget::query()->where('scope_type', 'order')->sole()->limit_micro);
        }
    }

    public function test_سقفُ_شهره_امتلأ_فينتظر_الشهرَ_التالي_ولا_يُنادي(): void
    {
        $d = $this->hired(['month_cap' => '1', 'run_cap' => '1']);
        $first = $this->reviewed($d);
        AiUsageEvent::query()->where('run_id', $first->id)->update(['cost_micro' => 999_999]);
        $this->sent = [];
        $t = $this->given($d, 'ثانية');
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame([[], 'queued', '2027-01-01'], [$this->sent, $r->state, $r->not_before?->format('Y-m-d')]);
        $this->assertStringContainsString('2027-01-01', (string) $r->why);
        // من رفع السقفَ لا ينتظر: يعيده الآن. ومن ليس مسؤولاً عنه لا يعيده
        $this->assertFalse(Orders::again($this->person('زميل', [$this->alpha->id]), $r->load('deployment'))['ok']);
        AiUsageEvent::query()->where('run_id', $first->id)->update(['cost_micro' => 485]);
        DB::table('ai_budget_periods')->where('budget_id', $d->id)->update(['spent_micro' => 485]);
        $this->assertTrue(Orders::again($this->lead, $r)['ok']);
        Runner::tick();
        $this->assertSame('review', $r->fresh()->state, (string) $r->fresh()->why);
    }

    public function test_ميزانيةُ_اليوم_امتلأت_فيُعاد_غداً_وما_لا_يسعه_السقفُ_لا_يُعاد(): void
    {
        $make = fn (int $limit, int $spent, int $held) => tap(AiBudget::create(['key' => 'd' . $limit . $spent . $held, 'label' => 'يوم', 'scope_type' => 'research', 'scope_id' => 'r1', 'period' => 'daily', 'limit_micro' => $limit, 'enforce' => true, 'enabled' => true]),
            fn (AiBudget $b) => AiBudgets::periodRow($b)->forceFill(['spent_micro' => $spent, 'reserved_micro' => $held])->save());
        $ask = fn () => AiBudgets::reserve(['research_id' => 'r1'], 60);
        $b = $make(100, 50, 0);
        $this->assertSame('2027-01-01 00:00', $ask()['retry_at']->format('Y-m-d H:i'));
        $this->assertTrue(AiBudgets::reserve(['research_id' => 'r2'], 60)['ok']);   // دراسةٌ أخرى لا يعنيها
        $b->delete();
        $b = $make(100, 0, 50);   // حجزُ غيرِنا وحدَه: يُسأل بعد دقائق
        $this->assertSame('2026-12-31 08:35', $ask()['retry_at']->format('Y-m-d H:i'));
        $b->delete();
        $make(50, 0, 0);
        $this->assertNull($ask()['retry_at']);
    }

    /** مجموعُ أبعاد الموظفين = مجموعُ الدفتر المركزيّ، ومعه ما لا يُنسب والمجهولُ والفاشل */
    public function test_مجموعُ_الموظفين_هو_مجموعُ_الدفتر(): void
    {
        $this->reviewed($one = $this->hired());
        $two = $this->hired(['name' => 'منى']);
        $this->replies = [1 => 500, 2 => 500];
        $this->given($two);
        Runner::tick();
        $row = AiUsageEvent::query()->where('deployment_id', $one->id)->sole()->toArray();
        AiUsageEvent::query()->create(array_diff_key($row, ['id' => 1, 'deployment_id' => 1, 'run_id' => 1, 'order_id' => 1]) + ['cost_micro' => 7]);
        AiUsageEvent::query()->where('deployment_id', $two->id)->oldest('id')->first()?->update(['cost_micro' => null]);

        $m = Costs::month($this->owner);
        $ledger = AiUsageEvent::query()->where('feature', 'workforce')->where('status', '!=', 'released');
        $sum = fn (string $k) => array_sum(array_column($m['rows'], $k));
        $this->assertCount(3, $m['rows']);
        $this->assertSame([(clone $ledger)->count(), (clone $ledger)->whereNull('cost_micro')->count()], [$sum('calls'), $sum('unknown')]);
        $this->assertGreaterThan(0, $sum('unknown'));
        $this->assertSame([(clone $ledger)->count(), $sum('unknown')], [$m['total']['calls'], $m['total']['unknown']]);
        $this->assertTrue(BigDecimal::of($m['total']['spent'])->isEqualTo(BigDecimal::of((int) $ledger->sum('cost_micro'))->dividedBy(1_000_000, 4, \Brick\Math\RoundingMode::HALF_UP)));
    }

    public function test_كلُّ_قارئٍ_ما_له_وحدَه(): void
    {
        $this->reviewed($this->hired());
        $other = $this->person('مسؤول آخر', [$this->alpha->id]);
        $his = $this->hired(['name' => 'منى', 'responsible' => (string) $other->id]);
        $this->given($his, by: $other->fresh());
        Runner::tick();
        $this->assertSame([$his->id], array_column(Costs::month($other)['rows'], 'id'));
        $this->assertNull(Costs::month($this->person('زميل', [$this->alpha->id])));
        $stranger = $this->person('مدير شركة أخرى', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1, 'monitor' => 1]);
        $this->assertSame([], Costs::month($stranger)['rows']);
        $this->actingAs($this->boss)->get('/ai/workforce')->assertOk()->assertDontSee('الكلفة هذا الشهر');
        $this->actingAs($this->owner)->get('/ai/workforce')->assertOk()->assertSee('الكلفة هذا الشهر');
    }

    public function test_هجرةُ_الأعمدة_تنسب_ما_سبقها_وتُجرَّب_عودتُها(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $m = require database_path('migrations/2027_01_12_000101_ai_spend_by_office_and_order.php');
        $m->down();
        $m->up();
        $e = DB::table('ai_usage_events')->where('correlation', $r->id)->first();
        $this->assertSame([$r->id, $r->task_id, $d->id], [$e->run_id, $e->order_id, $e->deployment_id]);
    }

    public function test_سقفٌ_على_ما_لا_وجودَ_له_لا_يُحفظ(): void
    {
        $this->actingAs($this->owner);
        $this->identityConfirmed();
        $this->post(route('ai.budgets.store'), ['key' => 'x', 'label' => 'x', 'scope_type' => 'order', 'scope_id' => 'nothing', 'period' => 'total', 'limit_amount' => '1'])->assertSessionHasErrors('scope_id');
        $this->assertSame(0, AiBudget::query()->count());
    }
}
