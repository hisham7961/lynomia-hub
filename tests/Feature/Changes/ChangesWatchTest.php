<?php

namespace Tests\Feature\Changes;

use App\Models\Budget;
use App\Models\HubNotification;
use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\ActionCenter;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeFollowUp;
use App\Support\Insights\Changes\ChangeWatch;
use App\Support\Insights\Changes\PaymentLimit;
use App\Support\Insights\Changes\PlanDrift;
use App\Support\Insights\OneCause;
use App\Support\Insights\Planning\BudgetWatch;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanWatch;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;

/** تنبيهٌ واحدٌ لكلِّ ملاحظةٍ لمن يقرأ مصدرَها، ومهمّةٌ واحدةٌ لكلِّ مجموعةٍ بقرار إنسان، وسببٌ واحدٌ لا يصير سطرين */
class ChangesWatchTest extends ChangesCase
{
    /** @return array<string, string> ما وراء المفتاح ⇒ حالُه */
    private function states(string $group): array
    {
        $out = [];
        foreach ($this->alerts($group) as $a) $out[substr($a->dedup_key, strlen($a->domain) + 38)] = $a->status;

        return $out;
    }

    /** @return list<string> */
    private function told(User $u): array
    {
        return HubNotification::where('user_id', $u->id)->where('kind', 'alert')->orderBy('id')->pluck('text')->map('strval')->all();
    }

    public function test_one_alert_for_each_change_to_those_who_read_its_source(): void
    {
        $this->everyChange();
        $full = $this->reader([$this->co->id], self::everything());
        $sales = $this->reader([$this->co->id]);
        $nameless = $this->reader([$this->co->id], array_diff_key(self::everything(), ['clients' => 1, 'suppliers' => 1]));
        $priceless = $this->reader([$this->co->id], self::everything(), ['field_rules' => ['purchases' => ['amount' => 'hide']]]);
        $them = $this->reader([$this->company('شركة باء')->id], self::everything());
        $half = $this->reader([$this->co->id], ['fin' => ['v' => 1], 'entries' => ['v' => 1]]);   // القيودُ بلا دليل الحسابات: ليس قارئَ دفاتر

        $this->artisan('hub:changes-watch')->assertSuccessful();
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $c = $this->src->connection_id;
        $this->assertSame(['margin:2026-05' => 'triggered', "expense:2026-05:{$this->src->id}:61" => 'triggered'], array_filter($this->states('books'), fn ($k) => ! str_starts_with($k, 'large'), ARRAY_FILTER_USE_KEY));
        $this->assertCount(3, $this->states('books'));
        $this->assertSame(["customer_share:c:{$c}:7", "customer_share:c:{$c}:9"], array_keys($this->states('customers')));
        $this->assertCount(1, $this->states('sales'));
        $this->assertSame(["supplier_price:{$c}:501:1:KWD", "supplier_share:{$c}:501"], array_keys($this->states('purchases')));

        // ثمانيةٌ لمن يقرأ كلَّ شيء، ومرّةً واحدةً مهما تكرّر الرصد
        $this->assertCount(8, $this->told($full));
        $this->assertCount(1, $this->told($sales));
        $this->assertCount(4, $this->told($nameless));
        $this->assertCount(6, $this->told($priceless));
        $this->assertSame([], $this->told($them));
        $this->assertCount(1, $this->told($half));

        // ولا مبلغَ في نصٍّ وصل إلى أحد: ما فيه نسبٌ وتواريخ
        foreach (HubNotification::where('kind', 'alert')->pluck('text') as $t) $this->assertDoesNotMatchRegularExpression('/\d+\.\d{3}|\b(5000|3000|1000|600|400|350|240)\b/', (string) $t);

        $seen = fn (User $u, string $g) => AlertFindings::visible(DB::table('alert_instances')->where('domain', ChangeCatalogue::GROUPS[$g]['domain']), $u)->count();
        $this->assertSame([3, 2, 1, 2], array_map(fn ($g) => $seen($full, $g), ['books', 'customers', 'sales', 'purchases']));
        $this->assertSame([0, 0, 1, 0], array_map(fn ($g) => $seen($sales, $g), ['books', 'customers', 'sales', 'purchases']));
        $this->assertSame([3, 0, 1, 0], array_map(fn ($g) => $seen($nameless, $g), ['books', 'customers', 'sales', 'purchases']));
        $this->assertSame([0, 0, 0, 0], array_map(fn ($g) => $seen($them, $g), ['books', 'customers', 'sales', 'purchases']));
        $this->assertSame([0, 0, 1, 0], array_map(fn ($g) => $seen($half, $g), ['books', 'customers', 'sales', 'purchases']));
    }

    public function test_a_change_that_goes_closes_its_alert_alone(): void
    {
        $this->everyChange();
        $w = new ChangeWatch('books');
        $w->check($this->co->id);
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 61)->where('entry_day', '2026-05-20')->update(['debit' => '100']);
        $r = $w->check($this->co->id);
        $this->assertSame([2, 0, 1], [$r['open'], $r['raised'], $r['closed']]);
        $this->assertSame('resolved', $this->states('books')["expense:2026-05:{$this->src->id}:61"]);
        $this->assertSame('triggered', $this->states('books')['margin:2026-05']);

        // والشهرُ الذي بعده بهامشٍ عاد: يُغلق ما قيل عن مايو
        $this->travelTo('2026-07-15 10:00:00');
        $this->booksOn(throughUtc: '2026-07-15 06:00:00');
        $this->month('2026-06', '1000', '400', '100');
        $w->check($this->co->id);
        $this->assertSame('resolved', $this->states('books')['margin:2026-05']);
    }

    public function test_what_is_unknown_today_keeps_its_alert_and_does_not_stop_the_others(): void
    {
        $this->everyChange();
        (new ChangeWatch('books'))->check($this->co->id);
        (new ChangeWatch('purchases'))->check($this->co->id);

        // وصل حسابٌ بلا نوع: الهامشُ يُعرض ولا يُحكم به، فلا يُغلق تنبيهُه ولو نزل. والمصروفُ والدفعاتُ يُحكم بهما
        $this->account(99, '9900', 'بلا نوع', null);
        $this->entry('2026-05-11', [[99, '7', '0'], [10, '0', '7']]);
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 50)->where('entry_day', '2026-05-12')->update(['debit' => '100']);
        DB::table('odoo_payments')->where('amount', '5000')->update(['removed_at' => now()]);
        $r = (new ChangeWatch('books'))->check($this->co->id);
        $this->assertSame(['ok', 1], [$r['outcome'], $r['closed']]);
        $this->assertSame('triggered', $this->states('books')['margin:2026-05']);

        // ومصدرٌ توقّف لا يرفع ولا يُغلق
        $this->supplied(throughUtc: '2026-05-20 20:59:59');
        DB::table('odoo_purchase_orders')->update(['removed_at' => now()]);
        $this->assertSame('unknown', (new ChangeWatch('purchases'))->check($this->co->id)['outcome']);
        $this->assertSame(['triggered', 'triggered'], array_values($this->states('purchases')));
        $this->supplied(throughUtc: '2026-06-15 06:00:00');
        (new ChangeWatch('purchases'))->check($this->co->id);
        $this->assertSame(['resolved', 'resolved'], array_values($this->states('purchases')));
    }

    public function test_many_large_payments_do_not_silence_the_margin(): void
    {
        $this->ledger();
        $this->payment('2026-01-05', '9000');
        foreach (range(1, 14) as $i) $this->payment('2026-06-0' . (1 + $i % 9), (string) (4000 + $i));
        PaymentLimit::set($this->owner, $this->co->id, '3000');
        $r = (new ChangeWatch('books'))->check($this->co->id);
        $this->assertSame(ChangeWatch::MAX_OPEN, $r['open']);
        $this->assertArrayHasKey('margin:2026-05', $this->states('books'));
        $this->assertArrayHasKey("expense:2026-05:{$this->src->id}:61", $this->states('books'));
    }

    public function test_switching_it_off_closes_everything(): void
    {
        $this->everyChange();
        $this->artisan('hub:changes-watch')->assertSuccessful();
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, $this->co->id, false, 'إطفاء');
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $this->assertSame(['resolved'], DB::table('alert_instances')->where('domain', 'like', 'change_%')->distinct()->pluck('status')->all());
        $this->assertSame([0], array_unique(array_map(fn ($g) => DB::table('ai_proposals')->where('kind', "change_{$g}_followup")->where('status', 'open')->count(), array_keys(ChangeCatalogue::GROUPS))));
    }

    public function test_one_task_for_each_group_by_a_person_who_reads_it(): void
    {
        $this->everyChange();
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $full = $this->reader([$this->co->id], self::everything());
        $sales = $this->reader([$this->co->id], ['fin' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]]);
        $books = ChangeFollowUp::for('books');
        $s = $books->state($full, $this->co->id);
        $this->assertNotNull($s['proposal']);
        $this->assertSame(0, Task::count());
        // من لا يقرأ الدفاترَ لا يُقال له إن فيها ما يُتابَع
        $this->assertSame(['task' => null, 'taken' => false, 'proposal' => null, 'can_decide' => false, 'draft' => null], $books->state($sales, $this->co->id));
        $this->assertFalse($books->open($sales, $this->co->id, [])['ok']);

        // والنصُّ بلا مبلغٍ ولا اسم، ويسأل عمّا لوحظ وحدَه
        foreach (array_keys(ChangeCatalogue::GROUPS) as $g) {
            $d = ChangeFollowUp::for($g)->state($full, $this->co->id)['draft'];
            $this->assertNotNull($d, $g);
            foreach (['الواحة', 'الضيافة', 'الشرق', 'مولّد', 'تسويق', '5000', '%'] as $no) $this->assertStringNotContainsString($no, $d['title'] . $d['body'], $g);
        }
        $this->assertStringContainsString('الهامش', $s['draft']['body']);

        $go = $books->open($full, $this->co->id, []);
        $this->assertTrue($go['ok'], (string) ($go['why'] ?? ''));
        $this->assertFalse($books->open($full, $this->co->id, [])['created']);
        $this->assertSame(1, Task::count());
        $this->assertSame((string) $this->co->id, (string) Task::firstOrFail()->company_id);

        // والمرفوضُ لا يعود ما بقيت الحالُ نفسُها
        $buy = ChangeFollowUp::for('purchases');
        $this->assertTrue($buy->reject($full, $this->co->id, 'عقدٌ معلوم')['ok']);
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $this->assertNull($buy->state($full, $this->co->id)['proposal']);
        $this->assertNotNull(ChangeFollowUp::for('customers')->state($full, $this->co->id)['proposal']);
        $this->assertArrayHasKey($buy->watch()->kind(), ProposalService::KINDS);
    }

    public function test_the_alert_opens_its_record_and_is_withheld_once_the_right_goes(): void
    {
        $this->everyChange();
        $full = $this->reader([$this->co->id], self::everything());
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $n = HubNotification::where('user_id', $full->id)->where('text', 'like', '%مصنع الشرق%')->orderBy('id')->firstOrFail();
        $screen = NotificationLink::screen($n);
        $this->assertSame(['change', $this->co->id], [$screen['name'], $screen['params']['company']]);
        $this->actingAs($full)->get((string) $n->link)->assertOk()->assertSee('مصنع الشرق');

        $this->assertFalse(NotificationLink::withheld($full, $n));
        $full->role->forceFill(['matrix' => array_diff_key(self::everything(), ['suppliers' => 1])])->save();
        $this->assertTrue(NotificationLink::withheld($full->fresh(['role']), $n));
        $this->assertTrue(NotificationLink::withheld($full, ['link' => route('companychanges.show', ['company' => $this->co->id, 'what' => 'غيرُ معروف'], false)]));
    }

    // ── سببٌ واحدٌ لا يصير سطرين ──

    public function test_a_plan_and_a_budget_behind_are_read_here_and_told_once(): void
    {
        $this->ledger();
        $this->selling();
        foreach ([PlanAccess::FEATURE, Outlook::BUDGETS] as $f) CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'تجربة');
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1], 'budgets' => ['v' => 1]] + self::everything());
        $approver = $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1]] + self::everything(), ['flags' => ['approve' => 1]]);
        $this->identityConfirmed();

        // خطةُ السنة: مبيعاتٌ مفوترةٌ هدفُها 100000، والمفوترُ منها ألفٌ وأربعمئة
        $p = PlanDesk::start($u, (string) $this->co->id, 'خطة النمو', '2026-01-01', '2026-12-31');
        PlanDesk::draft($u, $p, fn ($v) => $v->update(['aim' => 'نموّ', 'owner_id' => $u->id]));
        $goal = Objective::create(['title' => 'هدف', 'company_id' => $this->co->id, 'date_start' => '2026-01-01', 'due' => '2026-12-31', 'status' => 'نشط']);
        KeyResult::create(['objective_id' => $goal->id, 'company_id' => $this->co->id, 'title' => 'نتيجة', 'start_value' => '0', 'target_value' => '100', 'current_value' => '90', 'source' => 'manual', 'weight' => 1]);
        PlanDesk::save($u, $p, 'points', null, ['kind' => 'swot', 'place' => 'strength', 'text' => 'فريق']);
        PlanDesk::save($u, $p, 'goals', null, ['objective_id' => $goal->id]);
        PlanDesk::save($u, $p, 'measures', null, ['metric' => 'sales.invoiced', 'target' => '100000', 'currency' => 'KWD', 'span' => 'plan']);
        PlanDesk::submit($u, $p);
        PlanDesk::decide($approver, $p, true, null);
        // وموازنةُ المصروف 100 للشهر، والمصروفُ أضعافُها
        $v = BudgetPlan::save($this->owner, $this->co->id, Basis::EXPENSE, '2026-01', 'KWD', array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '100']), null);
        $b = Budget::findOrFail($v->budget_id);
        BudgetPlan::submit($this->owner, $b);
        BudgetPlan::approve($this->owner, $b, BudgetPlan::fingerprint($b, BudgetPlan::open($b)));

        PlanWatch::check($p->refresh());
        (new BudgetWatch())->check($this->co->id);
        $this->artisan('hub:changes-watch')->assertSuccessful();
        $drift = PlanDrift::for($u, $this->co->id);
        $this->assertCount(2, $drift);
        $this->assertStringContainsString('خطة النمو', $drift[0]['title']);
        $this->assertStringContainsString('1%', $drift[0]['body']);
        $this->assertStringContainsString('فوق الموازنة', $drift[1]['title']);

        // ومفتاحُ كلٍّ منهما مفتاحُ التنبيه القائم نفسُه، فهما لـ`OneCause` شيءٌ واحد
        $open = DB::table('alert_instances')->where('status', '!=', 'resolved')->whereIn('domain', ['strategy', 'budget_ahead'])->orderBy('id')->pluck('dedup_key')->all();
        $this->assertSame($open, array_column($drift, 'key'));
        $lines = OneCause::together([...array_map(fn (array $d) => ['key' => $d['key'], 'sev' => 'مهم', 'title' => $d['title']], $drift), ...array_map(fn ($k) => ['key' => (string) $k, 'sev' => 'مهم', 'title' => 'تنبيه', 'type' => 'alert'], $open)]);
        $this->assertCount(2, $lines);

        // وفي مركز العمل: لا مفتاحَ يتكرّر، ولا تنبيهَ ثانياً عن الخطة أو الموازنة
        $this->actingAs($this->owner);
        $keys = array_column(ActionCenter::signals(true)['visible'], 'key');
        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertSame(0, DB::table('alert_instances')->where('domain', 'like', 'change_%')->where(fn ($q) => $q->where('title', 'like', '%خطة%')->orWhere('title', 'like', '%موازنة%'))->count());

        // ومن لا يقرأ الخططَ ولا الموازنات لا يعرف أنهما تأخّرتا
        $this->assertSame([], PlanDrift::for($this->reader([$this->co->id], self::everything()), $this->co->id));
    }
}
