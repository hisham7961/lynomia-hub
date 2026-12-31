<?php

namespace Tests\Feature\HiddenFields;

use App\Models\AlertRule;
use App\Models\Budget;
use App\Models\Contract;
use App\Models\FinDocument;
use App\Models\Flow;
use App\Models\HubNotification;
use App\Models\Quote;
use App\Models\RecurringDoc;
use App\Models\User;
use App\Support\Finance\QuoteActions;
use App\Support\Platform\FlowRunner;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** الإشعارُ نصٌّ يُخزَّن ويُدفع إلى الجوال: يُكتب لكلِّ مستلمٍ بما يراه دورُه، وما خُزّن قديماً يُعرض بما يراه اليوم */
class MaskedNotificationsTest extends TestCase
{
    use MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    private function told(User $u, string $kind): ?string
    {
        $t = HubNotification::where('user_id', $u->id)->where('kind', 'like', $kind . '%')->orderBy('id')->value('text');

        return $t === null ? null : (string) $t;
    }

    public function test_a_quote_waiting_for_approval_names_its_amount_only_to_who_may_see_it(): void
    {
        $this->hubSetting('quotes.approve_amount', '1000');
        $no = $this->reader(['quotes' => ['total']], ['approve']);
        $yes = $this->reader([], ['approve']);
        $q = Quote::create(['doc_no' => 'Q-NOTE', 'title' => 'عرض كبير', 'total' => 734521, 'currency' => 'د.ك', 'status' => 'مسودة', 'pm_id' => $no->id, 'owner_id' => $yes->id]);
        $this->assertSame(QuoteActions::ESCALATED, QuoteActions::send($this->reader(), $q));
        $this->assertStringContainsString('734,521.000 د.ك', (string) $this->told($yes, 'approval'));
        $this->assertShows((string) $this->told($no, 'approval'), ['734,521'], ['عرض كبير', 'محجوبة عن دورك']);

        FlowRunner::fire('quote.accepted', 'quotes', $q);
        $this->assertStringContainsString('734,521.000 د.ك', (string) $this->told($yes, FlowRunner::QUOTE_WON));
        $this->assertShows((string) $this->told($no, FlowRunner::QUOTE_WON), ['734,521'], ['فاز العرض Q-NOTE']);
    }

    public function test_the_daily_run_writes_to_each_reader_what_their_role_sees(): void
    {
        $no = $this->reader(['fin' => ['total'], 'recur' => ['amount', 'next'], 'budgets' => ['amount']], ['monitor']);
        $yes = $this->reader([], ['monitor']);
        $cid = \App\Models\Company::create(['name_ar' => 'شركة'])->id;
        RecurringDoc::create(['name' => 'إيجار المكتب', 'kind' => 'مصروف', 'amount' => 734521, 'currency' => 'د.ك', 'cycle' => 'شهري', 'next' => now()->subDay()->toDateString(), 'status' => 'مفعّل', 'auto_post' => 1, 'company_id' => $cid]);
        FinDocument::create(['doc_no' => 'E-1', 'kind' => 'مصروف', 'total' => 950, 'currency' => 'د.ك', 'state' => 'مدفوعة', 'date' => now()->toDateString(), 'company_id' => $cid]);
        Budget::create(['name' => 'ميزانية التسويق', 'scope' => 'شركة', 'amount' => 1000, 'currency' => 'د.ك', 'alert_pct' => 80, 'status' => 'نشطة', 'company_id' => $cid,
            'date_from' => now()->startOfYear()->toDateString(), 'date_to' => now()->endOfYear()->toDateString()]);
        $this->artisan('hub:automation')->assertExitCode(0);

        $this->assertStringContainsString('734,521', (string) $this->told($yes, 'recur'));
        $this->assertShows((string) $this->told($no, 'recur'), ['734,521'], ['إيجار المكتب']);
        $this->assertStringContainsString('ميزانية التسويق', (string) $this->told($yes, 'budget:'));
        $this->assertNull($this->told($no, 'budget:'), 'التنبيهُ كلُّه قولٌ عن مبلغها');
    }

    public function test_an_alert_rule_reaches_only_who_sees_the_field_it_asks_about(): void
    {
        $no = $this->reader(['tasks' => ['due']], ['monitor']);
        $yes = $this->reader([], ['monitor']);
        \App\Models\Task::create(['title' => 'مهمة متأخرة', 'due' => now()->subDays(3)->toDateString(), 'status' => 'جديدة']);
        $rule = AlertRule::create(['name' => 'مهامّ متأخرة', 'mod' => 'tasks', 'field' => 'due', 'op' => 'أيام مضت أكثر من', 'val' => '1', 'status' => 'مفعّلة', 'chan' => 'داخل النظام']);
        $this->artisan('hub:automation')->assertExitCode(0);
        $this->assertNotNull($this->told($yes, 'rule:' . $rule->id));
        $this->assertNull($this->told($no, 'rule:' . $rule->id));
    }

    public function test_a_workflow_message_is_filled_with_the_receivers_fields(): void
    {
        [$no, $yes] = [$this->reader(['clients' => ['phone']]), $this->reader()];
        \App\Support\Platform\HubEvents::forgetListeners();
        Flow::create(['name' => 'عميل جديد', 'module' => 'clients', 'event' => 'created', 'enabled' => true, 'created_by' => $this->owner->id,
            'actions' => [['type' => 'notify', 'to' => $no->id, 'text' => 'اتصل بـ{name} على {phone}'], ['type' => 'notify', 'to' => $yes->id, 'text' => 'اتصل بـ{name} على {phone}']]]);
        FlowRunner::fire('created', 'clients', \App\Models\Client::create(['name' => 'عميل النور', 'phone' => '55512377']));
        $this->assertSame('اتصل بـعميل النور على 55512377', $this->told($yes, 'flow'));
        $this->assertSame('اتصل بـعميل النور على ••••', $this->told($no, 'flow'));
    }

    public function test_a_stored_notification_is_read_with_todays_mask(): void
    {
        $q = Quote::create(['doc_no' => 'Q-OLD', 'title' => 'عرض', 'total' => 734521, 'currency' => 'د.ك', 'status' => 'مقبول']);
        $c = Contract::create(['title' => 'عقد', 'type' => 'عقد عميل', 'status' => 'ساري', 'date_end' => '2031-04-05']);
        $u = $this->reader(['quotes' => ['total'], 'contracts' => ['end']]);
        foreach ([$u, $this->owner] as $to) {
            hub_notify($to->id, FlowRunner::QUOTE_WON, '🏆 فاز العرض Q-OLD — عرض (734,521.000 د.ك): ابدأ التسليم', 'quotes', $q->id);
            hub_notify($to->id, 'contract-exp:30', 'العقد «عقد» ينتهي في 2031-04-05', 'contracts', $c->id);
        }
        $this->assertShows($this->seenBy($this->owner, '/notifications'), [], ['734,521.000', '2031-04-05']);
        $this->assertShows($this->seenBy($u, '/notifications'), ['734,521', '2031-04-05'], ['فاز العرض Q-OLD', 'محجوب عن دورك', 'إشعارٌ فيه ما حُجب عن دورك']);
        // والجوالُ والعدّادُ المنبثق من القارئ نفسِه
        auth()->forgetGuards();
        $this->actingAs($u);
        $texts = HubNotification::where('user_id', $u->id)->get()->map(fn ($n) => hub_notification_text($u, $n))->implode(' ');
        $this->assertShows($texts, ['734,521', '2031-04-05'], ['Q-OLD']);
    }

    public function test_success_messages_do_not_print_hidden_totals(): void
    {
        $d = FinDocument::create(['doc_no' => 'INV-FL', 'kind' => 'فاتورة مبيعات', 'total' => 900100, 'paid' => 0, 'currency' => 'د.ك', 'state' => 'مرسلة', 'date' => now()->toDateString()]);
        $pay = fn (User $u) => (string) $this->actingAs($u)->post(route('fin.act', $d->id), ['do' => 'pay', 'amount' => 100100])->assertRedirect()->getSession()->get('ok');
        $this->assertShows($pay($this->reader(['fin' => ['total']])), ['800,000', '800000'], ['المتبقي محجوب عن دورك']);
        $this->assertStringContainsString('699,900', $pay($this->owner));
    }
}
