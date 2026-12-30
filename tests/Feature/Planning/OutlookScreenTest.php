<?php

namespace Tests\Feature\Planning;

use App\Models\Approval;
use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\PlanningCashFloor;
use App\Models\PlanningTrial;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Planning\Outlook;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\CashFloor;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;

class OutlookScreenTest extends PlanningCase
{
    private function months(string $amount): array
    {
        return array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => $amount]);
    }

    public function test_the_page_answers_its_three_questions_and_a_trial_writes_nothing(): void
    {
        $this->story('5000');
        $u = $this->planner();
        $was = DB::table('odoo_ledger_lines')->count();
        $url = route('companyoutlook.index', ['company' => $this->co->id]);
        $this->actingAs($u)->get($url)->assertOk()->assertSeeInOrder(['هل نصل؟', 'لا موازنةَ يُقاس عليها', 'متى يضيق النقد؟', 'لا ينزل النقدُ عن الصفر', 'ماذا أفعل؟', 'جرّب: ماذا لو؟'])
            ->assertDontSee('بعد التجربة');
        $this->actingAs($u)->get($url . '&delay=30')->assertOk()->assertSee('بعد التجربة')->assertSee('يتأخّر كلُّ تحصيلٍ 30 يوماً عمّا اعتدناه');
        $this->actingAs($u)->get($url . '&sales=كثير')->assertOk()->assertSee('لم تُحسب التجربة')->assertDontSee('بعد التجربة');
        $this->actingAs($u)->get($url . '&basis=books.profit&sales=5')->assertOk()->assertSee('أثرُ التجربة على الربح لا يُحسب هنا');
        $this->assertSame([$was, 0], [DB::table('odoo_ledger_lines')->count(), PlanningTrial::count()]);
        $this->actingAs($u)->get($url . '&basis=nothing')->assertNotFound();
    }

    /** الدفترُ يُقرأ مرّةً في الصفحة: لا القراءةُ ولا التجربةُ ولا المتابعةُ تعيد استعلاماً على سطوره */
    public function test_the_page_does_not_read_the_same_ledger_rows_twice(): void
    {
        $this->story('5000');
        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '900000', 'currency' => 'KWD', 'set_by' => $this->owner->id]);
        $u = $this->planner();
        DB::enableQueryLog();
        $this->actingAs($u)->get(route('companyoutlook.index', ['company' => $this->co->id, 'delay' => 30]))->assertOk()->assertSee('تابِع تدبيرَ');
        // «أوّلُ يومٍ في الدفتر» صفٌّ واحدٌ من الفهرس، لا قراءةٌ للسطور
        $read = array_filter(array_map(fn (array $q) => str_contains($q['query'], 'odoo_ledger_lines') && ! str_ends_with($q['query'], 'asc limit 1') ? $q['query'] . json_encode($q['bindings']) : null, DB::getQueryLog()));
        $this->assertNotSame([], $read);
        $this->assertSame([], array_keys(array_filter(array_count_values($read), fn (int $n) => $n > 1)));
    }

    /** التجربةُ الصفريّةُ هي الواقعُ، وتجربةُ المبيعات تحرّك ما بقي وحدَه: 4 شهورٍ × 1000 */
    public function test_the_year_end_of_a_trial_moves_only_what_is_left(): void
    {
        $this->story('5000');
        $zero = Outlook::read($this->owner, $this->co->id, ['sales' => '0', 'price' => '0', 'delay' => '0', 'expense' => '0']);
        $this->assertSame(json_encode($zero), json_encode(Outlook::read($this->owner, $this->co->id)));
        $o = Outlook::read($this->owner, $this->co->id, ['sales' => '10']);
        $this->assertSame(['12000.000', '12400.000'], [$o['reach']['year_end']['expected'], $o['reach']['trial']['expected']]);
        $o = Outlook::read($this->owner, $this->co->id, ['basis' => Basis::EXPENSE, 'expense' => '50']);
        $this->assertSame(['1200.000', '1400.000'], [$o['reach']['year_end']['expected'], $o['reach']['trial']['expected']], 'سبتمبر إلى ديسمبر: أربعُ مرّات');
    }

    public function test_saved_trials_belong_to_whoever_saved_them(): void
    {
        $this->story('5000');
        [$a, $b] = [$this->planner(), $this->planner()];
        $this->actingAs($a)->post(route('companyoutlook.trials.save'), ['company' => $this->co->id, 'name' => 'تأخّر الريان', 'delay' => '30'])->assertSessionHasNoErrors()->assertRedirect();
        $id = PlanningTrial::firstOrFail()->id;
        $url = route('companyoutlook.index', ['company' => $this->co->id]);
        $this->actingAs($a)->get($url)->assertSee('تأخّر الريان');
        $this->actingAs($b)->get($url)->assertDontSee('تأخّر الريان');
        $this->actingAs($b)->delete(route('companyoutlook.trials.delete', ['id' => $id]), ['company' => $this->co->id])->assertNotFound();
        $this->actingAs($a)->post(route('companyoutlook.trials.save'), ['company' => $this->co->id, 'name' => 'صفر'])->assertSessionHasErrors('name');
        $this->actingAs($a)->delete(route('companyoutlook.trials.delete', ['id' => $id]), ['company' => $this->co->id])->assertRedirect();
        $this->assertSame(0, PlanningTrial::count());
    }

    public function test_only_the_owner_writes_the_floor(): void
    {
        $this->story('5000');
        $go = fn (User $u, string $v) => $this->actingAs($u)->post(route('companyoutlook.floor'), ['company' => $this->co->id, 'floor' => $v]);
        $go($this->planner(null, ['approve' => 1]), '700')->assertForbidden();
        $go($this->owner, '-1')->assertSessionHasErrors('floor');
        $go($this->owner, '1.2345')->assertSessionHasErrors('floor');
        $go($this->owner, '٧٠٠٫٥')->assertSessionHasNoErrors();
        $this->assertTrue(\Brick\Math\BigDecimal::of(PlanningCashFloor::firstOrFail()->amount)->isEqualTo('700.5'));
        $this->assertSame(1, AuditEntry::where('action', CashFloor::AUDIT_SET)->count());
    }

    /** المحجوبُ لا يظهر ولا يُستنتج: لا الرصيدُ ولا الحدُّ ولا أثرُ التجربة عليه */
    public function test_whoever_cannot_see_bank_balances_sees_no_cash_anywhere(): void
    {
        $this->story('777123');
        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '654321', 'currency' => 'KWD', 'set_by' => $this->owner->id]);
        $see = $this->actingAs($this->planner())->get(route('companyoutlook.index', ['company' => $this->co->id, 'delay' => 30]))->assertOk()->getContent();
        $this->assertStringContainsString('654,321', $see);
        $m = self::fullMatrix();
        foreach ([array_merge($m, ['banks' => ['v' => 1]]), array_diff_key($m, ['payroll' => 1])] as $matrix) {
            $html = $this->actingAs($this->planner(matrix: $matrix))->get(route('companyoutlook.index', ['company' => $this->co->id, 'delay' => 30]))->assertOk()->getContent();
            foreach (['777', '654,321', '654321'] as $x) self::assertMaskedValueAbsent($x === '777' ? '777123' : $x, $html);
            $this->assertStringNotContainsString('أدنى نقطةٍ للنقد', $html);
        }
    }

    public function test_the_door_is_shut_to_other_companies_roles_clients_and_when_off(): void
    {
        $this->story('5000');
        $other = $this->company('شركة باء');
        $url = route('companyoutlook.index', ['company' => $this->co->id]);
        $budget = route('companyoutlook.budget', ['company' => $this->co->id]);
        foreach ([$url, $budget] as $x) {
            $this->actingAs($this->planner($other))->get($x)->assertNotFound();
            $this->actingAs($this->reader([$this->co->id], ['tasks' => ['v' => 1]]))->get($x)->assertForbidden();
        }
        $this->actingAs($this->planner(matrix: array_diff_key(self::fullMatrix(), ['budgets' => 1])))->get($budget)->assertForbidden();
        $post = ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01', 'months' => $this->months('5')];
        $this->actingAs($this->planner($other))->post(route('companyoutlook.budget.save'), $post)->assertNotFound();
        $this->assertSame(0, Budget::whereNotNull('basis')->count());

        CompanyFeatures::set($this->owner, Outlook::BUDGETS, $this->co->id, false, 'إطفاء');
        $this->actingAs($this->owner)->get($budget)->assertNotFound();
        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('موازنةُ المؤشّرات غيرُ مفعَّلة');
        CompanyFeatures::set($this->owner, Outlook::FORECAST, $this->co->id, false, 'إطفاء');
        $this->actingAs($this->owner)->get($url)->assertNotFound();
        $this->actingAs($this->owner)->get(route('companyoutlook.index'))->assertOk()->assertSee('لا شركةَ مفعَّلٌ لها');
        $this->actingAs($this->owner)->post(route('companyoutlook.floor'), ['company' => $this->co->id, 'floor' => '1'])->assertNotFound();
    }

    /** زرُّ «افتح الموازنة» في سجلّ الميزانية لا يظهر إلا لمن تُفتح له صفحتُها */
    public function test_the_budget_record_links_only_to_a_page_that_opens(): void
    {
        $this->sales(array_fill(0, 24, 1000));
        $make = function (string $basis): Budget {
            return Budget::findOrFail(BudgetPlan::save($this->owner, $this->co->id, $basis, '2026-01', 'KWD', array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '1000']), null)->budget_id);
        };
        $b = $make(Basis::SALES);
        $url = route('companyoutlook.budget', ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01']);
        $has = function ($u) use ($b, $url): bool {
            $html = html_entity_decode((string) $this->actingAs($u)->get(route('m.show', ['budgets', $b->id]))->assertOk()->getContent());
            $open = $this->get($url)->status() === 200;
            $this->assertSame($open, str_contains($html, $url), 'الزرُّ والصفحةُ سواء');

            return $open;
        };
        $this->assertTrue($has($this->planner()));
        $this->assertFalse($has($this->planner(matrix: ['budgets' => ['v' => 1]])), 'يرى الميزانيات ولا يرى المبيعات');
        $this->assertFalse($has($this->reader([$this->co->id], self::fullMatrix(), ['field_rules' => ['budgets' => ['amount' => 'hide']]])));
    }

    public function test_a_budget_goes_from_draft_to_in_force_through_the_screen(): void
    {
        $this->story('5000');
        [$writer, $boss] = [$this->planner(), $this->planner(null, ['approve' => 1])];
        $k = ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01'];
        $page = route('companyoutlook.budget', $k);
        $this->actingAs($writer)->get($page . '&total=12000&how=even')->assertOk()->assertSee('value="1000.000"', false);
        $seen = fn (User $u): string => preg_match('/name="seen" value="([0-9a-f]*)"/', (string) $this->actingAs($u)->get($page)->assertOk()->getContent(), $m) === 1 ? $m[1] : 'لا بصمةَ في النموذج';
        $this->assertSame('', $empty = $seen($writer));
        $this->actingAs($writer)->post(route('companyoutlook.budget.save'), $k + ['seen' => $empty, 'months' => $this->months('1000'), 'note' => 'كالعام الماضي'])->assertSessionHasNoErrors()->assertRedirect($page);
        // من كانت صفحتُه مفتوحةً قبل هذا الحفظ لا يمحوه، ولا يرسل ما لم يرَه
        $late = $this->planner();
        $this->actingAs($late)->from($page)->post(route('companyoutlook.budget.save'), $k + ['seen' => $empty, 'months' => $this->months('7')])->assertSessionHasErrors('seen');
        $this->actingAs($late)->from($page)->post(route('companyoutlook.budget.submit'), $k + ['seen' => $empty])->assertSessionHasErrors('seen');
        $this->assertSame('12000.000', BudgetPlan::total(BudgetPlan::rows(BudgetPlan::open(Budget::where('basis', Basis::SALES)->firstOrFail()))));
        $this->actingAs($writer)->post(route('companyoutlook.budget.submit'), $k + ['seen' => $seen($writer)])->assertSessionHasNoErrors()->assertRedirect($page);
        $this->actingAs($writer)->get($page)->assertOk()->assertDontSee('اعتمد هذه الأرقام');
        $html = $this->actingAs($boss)->get($page)->assertOk()->assertSee('اعتمد هذه الأرقام')->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $html, $m);
        $this->actingAs($boss)->post(route('companyoutlook.budget.decide'), $k + ['do' => 'return', 'seen' => $m[1]])->assertSessionHasErrors('why');
        $this->actingAs($boss)->post(route('companyoutlook.budget.decide'), $k + ['do' => 'return', 'seen' => $empty, 'why' => 'سبب'])->assertSessionHasErrors('seen');
        $this->actingAs($boss)->post(route('companyoutlook.budget.decide'), $k + ['seen' => $m[1]])->assertSessionHasNoErrors()->assertRedirect($page);
        $this->actingAs($boss)->get(route('companyoutlook.index', $k))->assertOk()->assertSee('نصل إلى الموازنة إن بقي الحالُ كما كان، حتى في أدنى المدى');   // بشرطه: المدى من أخطاء ما مضى
        $b = Budget::where('basis', Basis::SALES)->firstOrFail();
        $this->actingAs($this->owner)->get(route('m.show', ['budgets', $b->id]))->assertOk()->assertSee('افتح الموازنة ونسخها');
        $this->actingAs($this->owner)->get(route('m.index', ['budgets']))->assertOk();
    }

    /** من تمرّ تعديلاتُه بالموافقات لا يعتمد من هنا */
    public function test_the_approval_queue_is_not_walked_around(): void
    {
        $this->story('5000');
        $boss = $this->planner(null, ['approve' => 1]);
        $v = BudgetPlan::save($this->planner(), $this->co->id, Basis::SALES, '2026-01', 'KWD', $this->months('5'), null);
        $this->assertNull(BudgetPlan::mayNotDecide($boss, $v));
        \App\Support\Platform\Settings::put('approval.rules', 'budgets:e', 'test');
        $u = $this->planner();
        $this->assertTrue(hub_needs_approval($u, 'budgets', 'e'));
        $this->assertStringContainsString("بالموافقات", (string) BudgetPlan::mayNotDecide($u, $v));

        // وما يرفضه حارسُ الموازنة لا يُصفّ في الطابور، وإغلاقُها يُصفّ ويُنفَّذ
        BudgetPlan::submit($this->owner, $b = Budget::findOrFail($v->budget_id));
        BudgetPlan::approve($boss, $b, BudgetPlan::fingerprint($b, $v));
        $now = ['name' => $b->name, 'scope' => 'شركة', 'companyId' => $this->co->id, 'period' => 'سنوي', 'from' => '2026-01-01', 'to' => '2026-12-31', 'amount' => '60', 'currency' => $b->currency, 'status' => 'نشطة'];
        foreach (['amount' => '99', 'status' => 'مسودة'] as $k => $bad) $this->actingAs($u)->put(route('m.update', ['budgets', $b->id]), [$k => $bad] + $now)->assertSessionHasErrors($k);
        $this->assertSame(0, Approval::count());
        $this->put(route('m.update', ['budgets', $b->id]), ['status' => 'مغلقة'] + $now)->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('approvals.approve', Approval::sole()->id))->assertSessionHasNoErrors();
        $this->assertSame(['مغلقة', '60.000', 'معتمد'], [$b->fresh()->status, (string) $b->fresh()->amount, Approval::sole()->status]);
    }

    public function test_the_mobile_link_and_a_withheld_notification(): void
    {
        $this->story('5000');
        $link = route('companyoutlook.index', ['company' => $this->co->id, 'part' => 'cash'], false);
        $this->assertSame(['name' => 'outlook', 'params' => ['company' => $this->co->id, 'part' => 'cash']], NotificationLink::screenOf($link));
        $this->assertFalse(NotificationLink::withheld($this->planner(), ['link' => $link]));
        $noCash = $this->planner(matrix: array_merge(self::fullMatrix(), ['banks' => ['v' => 1]]));
        $this->assertTrue(NotificationLink::withheld($noCash, ['link' => $link]));
        $this->assertFalse(NotificationLink::withheld($noCash, ['link' => route('companyoutlook.index', ['company' => $this->co->id, 'part' => 'budget'], false)]));
    }
}
