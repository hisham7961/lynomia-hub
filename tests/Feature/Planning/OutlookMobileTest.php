<?php

namespace Tests\Feature\Planning;

use App\Models\Approval;
use App\Models\Budget;
use App\Models\PlanningCashFloor;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Planning\CashWatch;
use App\Support\Insights\Planning\Outlook;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Mobile\MobileOpenApi;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** رقمُ الشاشة وبابُها من الهاتف، والتجربةُ لا تكتب، والقرارُ مهمّةٌ واحدة */
class OutlookMobileTest extends PlanningCase
{
    use InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/ops/outlook';

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    public function test_the_screen_s_reading_and_trial(): void
    {
        $this->story('5000');
        $u = $this->planner();
        $h = $this->as($u);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.outlook', true);
        $o = Outlook::read($u, $this->co->id, ['delay' => '30']);
        $d = $h->getJson(self::B . '?company=' . $this->co->id . '&delay=30')->assertOk()->json('data');
        $this->assertSame([$o['reach']['year_end']['expected'], $o['cash']['expected']['end'], $o['cash_trial']['expected']['end'], $o['verdict']], [$d['reach']['year_end']['expected'], $d['cash']['expected']['end'], $d['cash_trial']['expected']['end'], $d['verdict']]);
        $this->assertSame([91, 13], [count($d['cash']['days']), count($d['cash']['weeks'])]);
        $this->assertNull($h->getJson(self::B)->assertOk()->json('data.cash_trial'));
        $this->assertStringContainsString('الأيّام', (string) $h->getJson(self::B . '?delay=9999')->assertOk()->json('data.lever_error'));
        $h->getJson(self::B . '?company[]=x&basis[]=y&sales[]=1')->assertOk();
        $h->getJson(self::B . '?basis=nope')->assertNotFound();
        // وكلُّ مفتاحٍ يعود له وصف
        $spec = MobileOpenApi::spec();
        foreach (['OpsOutlookReach' => $d['reach'], 'OpsOutlookCash' => $d['cash'], 'OpsOutlookCashTrial' => $d['cash_trial']] as $n => $is) $this->assertSame([], array_values(array_diff(array_keys($is), array_keys($spec['components']['schemas'][$n]['properties']))), $n);
        $top = $spec['paths'][self::B]['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['properties'];
        $this->assertSame([], array_values(array_diff(array_keys($d), array_keys($top))));
    }

    /** وصفوفُ النقد كذلك: التزامٌ مضى موعدُه، وآخرُ في الدفاتر بقيده، وثالثٌ في وحدتين، ومتأخّرٌ لا تُعرف عادتُه */
    public function test_every_key_in_the_cash_rows_is_described(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '10000', '0'], [8, '0', '10000']]);
        $this->entry('2026-07-01', [[2, '500', '0', ['due_day' => '2026-07-31']], [4, '0', '500']], ['partner_odoo_id' => 7, 'move_type' => 'out_invoice']);
        $this->entry('2026-09-05', [[3, '0', '75', ['due_day' => '2026-09-21']], [5, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice', 'move_name' => 'BILL/2026/0007']);
        $this->subscriptionRow('بريد', '2026-09-20', '75', 'سنوي');
        $this->subscriptionRow('تخزين', '2026-09-08', '40', 'سنوي');
        $this->recurringRow('رخصة', '2026-10-01', '30', 'سنوي');
        $this->subscriptionRow('رخصة', '2026-10-01', '30', 'سنوي');
        $c = $this->as($this->planner())->getJson(self::B)->assertOk()->json('data.cash');
        $this->assertSame([false, 'BILL/2026/0007', 'رخصة'], [$c['stuck']['measured'], $c['same'][0]['document'], $c['twice'][0]['with']]);
        $this->assertSame([['تخزين', '2026-09-08', '2026-09-10']], array_values(array_map(fn (array $x) => [$x['name'], $x['on'], $x['day']], array_filter($c['items'], fn (array $x) => $x['on'] !== $x['day']))));
        $is = MobileOpenApi::spec()['components']['schemas']['OpsOutlookCash']['properties'];
        foreach (['items', 'same', 'twice', 'weeks', 'days', 'past', 'basis'] as $k) $this->assertSame([], array_values(array_diff(array_keys($c[$k][0]), array_keys($is[$k]['items']['properties']))), $k);
        $this->assertSame([], array_values(array_diff(array_keys($c['stuck']), array_keys($is['stuck']['properties']))));
    }

    public function test_one_task_by_a_person_and_a_refusal_with_its_reason(): void
    {
        $this->story('5000');
        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '900000', 'currency' => 'KWD', 'set_by' => $this->owner->id]);
        (new CashWatch())->check($this->co->id);
        $h = $this->as($this->planner());
        $h->getJson(self::B)->assertOk()->assertJsonPath('data.followup.cash.proposed', true);
        $body = ['company' => $this->co->id, 'of' => 'cash'];
        $h->postJson(self::B . '/followup', ['of' => 'x'] + $body)->assertStatus(422);
        $h->postJson(self::B . '/followup', $body, ['Idempotency-Key' => 'k-1'])->assertCreated()->assertJsonPath('data.task.id', Task::sole()->id);
        $h->postJson(self::B . '/followup', $body, ['Idempotency-Key' => 'k-1'])->assertCreated();
        $h->postJson(self::B . '/followup', $body)->assertOk()->assertJsonPath('data.created', false);
        $h->postJson(self::B . '/followup/reject', $body)->assertStatus(422);
        $this->assertSame(1, Task::count());
    }

    /** تعديلُ مبلغ موازنةِ مؤشّرٍ لا يُصفّ في الموافقات من الهاتف أيضاً: يُعتمد فلا يُنفَّذ */
    public function test_a_change_the_budget_refuses_is_not_queued(): void
    {
        $this->story('5000');
        $v = BudgetPlan::save($this->owner, $this->co->id, Basis::SALES, '2026-01', 'KWD', array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '5']), null);
        BudgetPlan::submit($this->owner, $b = Budget::findOrFail($v->budget_id));
        BudgetPlan::approve($this->owner, $b, BudgetPlan::fingerprint($b, $v));
        $this->hubSetting('approval.rules', 'budgets:e');
        $h = $this->as($this->planner());
        $h->patchJson('/api/mobile/v1/budgets/' . $v->budget_id, ['amount' => 99])->assertStatus(422);
        $this->assertSame(0, Approval::count());
        $h->patchJson('/api/mobile/v1/budgets/' . $v->budget_id, ['status' => 'مغلقة'])->assertStatus(202);
        $this->assertSame(1, Approval::count());
    }

    public function test_the_same_doors_as_the_web(): void
    {
        $this->story('5000');
        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '654321', 'currency' => 'KWD', 'set_by' => $this->owner->id]);
        $q = '?company=' . $this->co->id;
        $r = $this->as($this->planner(matrix: array_merge(self::fullMatrix(), ['banks' => ['v' => 1]])))->getJson(self::B . $q . '&delay=30')->assertOk()->assertJsonPath('data.cash.state', 'cash_hidden')->assertJsonPath('data.cash_trial', null);
        $this->assertStringNotContainsString('654321', $r->getContent());
        $r = $this->as($this->planner(matrix: array_diff_key(self::fullMatrix(), ['payroll' => 1])))->getJson(self::B . $q)->assertOk()->assertJsonPath('data.cash.opening', null);
        $this->assertStringNotContainsString('654321', $r->getContent());
        $other = $this->company('شركة باء');
        $this->as($this->planner($other))->getJson(self::B . $q)->assertForbidden();
        $this->source($other, 'KWD');
        CompanyFeatures::set($this->owner, 'sources.odoo_mirror', $other->id, true, 'تجربة');
        $this->plan($other);
        $this->as($this->planner($other))->getJson(self::B . $q)->assertNotFound();
        $this->as($this->reader([$this->co->id], ['tasks' => ['v' => 1]]))->getJson(self::B . $q)->assertForbidden();
        foreach ([Outlook::BUDGETS, Outlook::FORECAST] as $k) CompanyFeatures::set($this->owner, $k, $this->co->id, false, 'إطفاء');
        $this->as($this->planner())->getJson(self::B . $q)->assertForbidden();
    }
}
