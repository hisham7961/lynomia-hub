<?php

namespace Tests\Feature\Platform;

use App\Models\AlertRule;
use App\Models\Approval;
use App\Models\AuditEntry;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\Flow;
use App\Models\HubNotification;
use App\Models\Incident;
use App\Models\OutboxMessage;
use App\Models\PushDelivery;
use App\Models\PushToken;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Collaboration\NotificationUrgency;
use App\Support\Collaboration\QuietHours;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\AlertFindings;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\FlowRunner;
use App\Support\Push\PushProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\FakePushProvider;
use Tests\TestCase;

/**
 * **ساعاتُ الهدوء وقناةُ كلِّ نوع** (D-046): الجرسُ فوريّ دائماً، وما ليس حرجاً ينتظر نهايةَ الهدوء على
 * الجوال وتلجرام والبريد، فلا يُفقد ولا يُرسل مرّتين، وما زال سببُه لا يُرسل. ومطفأةً فكلُّ شيءٍ كما كان.
 */
class QuietHoursTest extends TestCase
{
    private FakePushProvider $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->phone = new FakePushProvider();
        app()->instance(PushProvider::class, $this->phone);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->hubSetting('notify.tg_token', 'T0K');
        $this->hubSetting('notify.tg_chat', '-100777');
        Carbon::setTestNow('2027-01-10 23:30:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function quiet(bool $on = true, int $from = 22, int $to = 7): void
    {
        Setting::updateOrCreate(['key' => 'notify.quiet'], ['value' => ['on' => $on, 'from' => $from, 'to' => $to]]);
        Cache::forget('settings:all');
    }

    private function device(User $u, string $token = 'tok-A'): PushToken
    {
        return PushToken::create(['installation_id' => (string) Str::uuid(), 'user_id' => $u->id, 'platform' => 'ios',
            'provider' => 'fcm', 'token' => $token, 'last_confirmed_at' => now()]);
    }

    private function deliver(array $opts = []): void
    {
        $this->artisan('hub:outbox', $opts)->assertExitCode(0);
    }

    private function morning(): void
    {
        Carbon::setTestNow('2027-01-11 07:02:00');
    }

    /** @return list<string> ما خرج إلى تلجرام: وجهتُه ونصُّه */
    private function telegram(): array
    {
        $out = [];
        foreach (Http::recorded() as [$req]) $out[] = $req['chat_id'] . '|' . $req['text'];

        return $out;
    }

    private function lowBankRule(array $more = []): AlertRule
    {
        return AlertRule::create($more + ['name' => 'رصيدٌ تحت الحد', 'mod' => 'banks', 'field' => 'balance', 'op' => 'أصغر من عمود', 'val' => 'minBal',
            'chan' => 'تلجرام', 'every' => 7, 'status' => 'مفعّلة']);
    }

    /** الرصيدُ حقلٌ حسّاس: قاعدتُه لا تصل من حُجب عنه */
    private function seesBalances(): void
    {
        $role = $this->employee->role;
        $role->update(['matrix' => ['banks' => ['fieldsec' => 1] + ($role->matrix['banks'] ?? [])] + $role->matrix]);
    }

    // ── النافذة ──────────────────────────────────────────────────────────────

    public function test_the_window_crosses_midnight_and_ends_on_its_hour(): void
    {
        $this->quiet();
        foreach (['2027-01-10 21:59:59' => null, '2027-01-10 22:00:00' => '2027-01-11 07:00:00', '2027-01-10 23:30:00' => '2027-01-11 07:00:00',
            '2027-01-11 00:00:00' => '2027-01-11 07:00:00', '2027-01-11 06:59:59' => '2027-01-11 07:00:00', '2027-01-11 07:00:00' => null, '2027-01-11 12:00:00' => null] as $at => $end) {
            $this->assertSame($end, QuietHours::until(Carbon::parse($at))?->toDateTimeString(), $at);
        }
        $this->quiet(true, 13, 15);
        foreach (['12:59' => null, '13:00' => '15:00', '14:59' => '15:00', '15:00' => null, '02:00' => null] as $at => $end) {
            $this->assertSame($end, QuietHours::until(Carbon::parse('2027-01-10 ' . $at))?->format('H:i'), $at);
        }
        $this->quiet(true, 9, 9);
        $this->assertNull(QuietHours::until(), 'بدايةٌ ونهايةٌ في الساعة نفسها لا مدّةَ بينهما');
        $this->quiet(false);
        $this->assertNull(QuietHours::until());
        $this->hubSetting('notify.quiet', 'قيمةٌ مكسورة');
        $this->assertNull(QuietHours::until(), 'قيمةٌ لا تُقرأ تعني مطفأ');
    }

    // ── الافتراضُ سلوكُ اليوم ────────────────────────────────────────────────

    public function test_off_as_shipped_nothing_waits_and_older_rows_go_out_as_before(): void
    {
        $this->assertFalse(QuietHours::window()['on'], 'القيمةُ المبذورة مطفأة');
        $this->device($this->owner);
        BankAccount::create(['name' => 'صندوق', 'balance' => 1, 'min_bal' => 5]);
        $rule = $this->lowBankRule();
        // صفٌّ كان في الطابور قبل الترحيل: بلا إشعارٍ ولا ختم
        DB::table('outbox')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'kind' => 'rule:' . $rule->id, 'channel' => 'tg',
            'text' => 'صفٌّ أقدم', 'state' => 'queued', 'created_at' => now()->subHour()]);

        (new AlertEngine())->daily();
        $this->assertCount(1, $this->phone->sent, 'الدفعُ فورَ الإشعار ولو كان منتصفَ الليل');
        $this->deliver();

        $this->assertCount(2, $this->telegram());
        $this->assertSame(['sent'], OutboxMessage::query()->distinct()->pluck('state')->all());
        $this->assertSame(0, OutboxMessage::where('channel', 'push')->count());
        $this->assertSame(0, OutboxMessage::whereNotNull('held_until')->count());
    }

    // ── التأجيل والإفراج ─────────────────────────────────────────────────────

    public function test_at_night_the_bell_rings_and_the_rest_waits_for_morning_and_leaves_once(): void
    {
        $this->quiet();
        $this->device($this->owner);
        BankAccount::create(['name' => 'صندوق', 'balance' => 1, 'min_bal' => 5]);
        $this->lowBankRule();
        (new AlertEngine())->daily();
        OutboxMessage::create(['outward_id' => $this->decided(), 'kind' => 'flow', 'channel' => 'mail', 'target' => 'team@example.test', 'text' => 'مسار', 'state' => 'queued', 'created_at' => now()]);
        Mail::fake();

        $this->assertSame(1, HubNotification::where('user_id', $this->owner->id)->where('kind', 'LIKE', 'rule:%')->count(), 'الجرسُ فوريّ');
        $this->assertCount(0, $this->phone->sent);
        $this->deliver();
        $this->deliver();
        $this->assertSame([], $this->telegram());
        $this->assertSame(['mail', 'push', 'tg'], OutboxMessage::where('state', 'queued')->orderBy('channel')->pluck('channel')->all());
        $this->assertSame(['2027-01-11 07:00:00'], OutboxMessage::query()->distinct()->pluck('held_until')->map(fn ($d) => $d->toDateTimeString())->unique()->values()->all());
        $this->assertStringNotContainsString('صندوق', (string) OutboxMessage::where('channel', 'push')->value('text'), 'صفُّ الدفع لا يحمل نصَّ الإشعار');

        // المركزُ لا يصيح: ما ينتظر نهايةَ الهدوء ليس عالقاً
        Carbon::setTestNow('2027-01-11 05:00:00');
        $this->deliver();
        $box = Health::check()['components']['outbox'];
        $this->assertSame(Health::HEALTHY, $box['status']);
        $this->assertSame(0, $box['data']['queued']);

        $this->morning();
        $this->deliver();
        $this->assertCount(1, $this->phone->sent);
        $this->assertCount(1, $this->telegram());
        $this->assertSame(0, OutboxMessage::where('state', '!=', 'sent')->count(), 'لا يُفقد المؤجَّل');
        $this->deliver();
        $this->assertCount(1, $this->phone->sent, 'ولا يُرسل مرّتين');
        $this->assertCount(1, $this->telegram());
        $this->assertSame(1, PushDelivery::count());
    }

    /** عمليّةٌ ماتت بعد الدفع وقبل أن تكتب «أُرسل»: يعود الصفُّ إلى الطابور ولا يُدفع الجهازُ ثانيةً */
    public function test_a_release_repeated_after_a_crash_skips_the_device_already_reached(): void
    {
        $this->quiet();
        $this->device($this->owner);
        hub_notify($this->owner->id, 'assign', 'مهمّة');
        $this->morning();
        $this->deliver();
        OutboxMessage::where('channel', 'push')->update(['state' => 'sending', 'claimed_at' => now()->subMinutes(20)]);
        $this->device($this->owner, 'tok-B');
        $this->deliver();
        $this->assertSame(['tok-A', 'tok-B'], array_column($this->phone->sent, 'token'));
    }

    public function test_turning_quiet_off_releases_what_was_held(): void
    {
        $this->quiet();
        $this->device($this->owner);
        hub_notify($this->owner->id, 'assign', 'مهمّة');
        $this->quiet(false);
        $this->deliver();
        $this->assertCount(1, $this->phone->sent);
    }

    // ── الحرجُ وما لا ينتظر ──────────────────────────────────────────────────

    public function test_the_urgent_is_declared_in_one_place_and_never_waits(): void
    {
        $this->quiet();
        $this->device($this->owner);
        $this->assertTrue(NotificationUrgency::is('sec'));
        $this->assertTrue(NotificationUrgency::is('approval_due'));
        $this->assertTrue(NotificationUrgency::is('error', 'CRITICAL'));
        $this->assertFalse(NotificationUrgency::is('error', 'WARNING'));
        $this->assertFalse(NotificationUrgency::is('approval'));

        hub_notify($this->owner->id, 'sec', 'دخولٌ غريب');
        hub_notify($this->owner->id, 'approval_due', 'تنتهي اليوم');
        $this->assertCount(2, $this->phone->sent);

        // عطلٌ حرج من سجلّ الأخطاء نفسِه
        ErrorLog::capture('php', 'انقطعت القاعدة', '/app/x.php', 9, null, ['severity' => 'CRITICAL']);
        // وتنبيهُ أعمالٍ حرج
        $company = Company::create(['name_ar' => 'ليلى التجارية', 'status' => 'نشطة']);
        AlertFindings::raise('t:crit', ['title' => 'توقّف الربط', 'severity' => 'critical', 'company_id' => $company->id, 'recipients' => [$this->owner->id]]);
        // وقاعدةٌ حرجة: الدفعُ وتلجرام معاً
        BankAccount::create(['name' => 'صندوق', 'balance' => 1, 'min_bal' => 5]);
        $this->lowBankRule(['severity' => 'critical']);
        (new AlertEngine())->daily();
        $this->assertSame(['alert', 'approval_due', 'error', 'rule', 'sec'], collect($this->phone->sent)->pluck('payload.category')->sort()->values()->all());
        $this->deliver();
        $this->assertCount(1, $this->telegram());
        $this->assertSame(0, OutboxMessage::where('state', 'queued')->count());
    }

    public function test_a_critical_incident_flow_does_not_wait_and_another_module_does(): void
    {
        $this->quiet();
        foreach (['incidents' => 'حادث', 'clients' => 'عميل'] as $module => $text) {
            Flow::create(['name' => $text, 'module' => $module, 'event' => 'created', 'enabled' => true, 'actions' => [['type' => 'tg', 'text' => $text]]]);
        }
        FlowRunner::fire('created', 'clients', Client::create(['name' => 'عميلٌ ليليّ']));
        FlowRunner::fire('created', 'incidents', Incident::create(['title' => 'توقّف', 'severity' => 'حرج', 'status' => 'مفتوح']));
        $this->deliver();
        $this->assertCount(1, $this->telegram());
        $this->assertStringContainsString('حادث', $this->telegram()[0]);
    }

    public function test_what_a_person_just_asked_for_and_outside_recipients_never_wait(): void
    {
        $this->quiet();
        Mail::fake();
        foreach (['otp', 'sign_otp', 'password_reset', 'account_activation', 'sign_link', 'sign_copy', 'sign_reminder'] as $k) {
            OutboxMessage::create(['outward_id' => $this->decided(), 'kind' => $k, 'channel' => 'tg', 'target' => '55', 'text' => $k, 'state' => 'queued', 'created_at' => now()]);
        }
        $this->deliver();
        $this->assertCount(7, $this->telegram());
    }

    /** سقفُ الدفعة لا يؤخّر الحرجَ خلف ما تراكم في ليلةٍ كاملة */
    public function test_after_the_night_the_urgent_leaves_first(): void
    {
        $this->quiet();
        foreach (range(1, 3) as $i) OutboxMessage::create(['outward_id' => $this->decided(), 'kind' => 'flow', 'channel' => 'tg', 'text' => "عاديّ {$i}", 'state' => 'queued', 'created_at' => now()]);
        $this->deliver();
        $this->morning();
        OutboxMessage::create(['outward_id' => $this->decided(), 'kind' => 'flow', 'channel' => 'tg', 'text' => 'حرج', 'urgent' => true, 'state' => 'queued', 'created_at' => now()]);
        $this->deliver(['--limit' => 1]);
        $this->assertSame(['-100777|حرج'], $this->telegram());
    }

    // ── ما زال سببُه ─────────────────────────────────────────────────────────

    public function test_what_no_longer_stands_by_morning_is_dropped_with_its_reason(): void
    {
        $this->quiet();
        $u = $this->employee;
        $this->device($u);
        $company = Company::create(['name_ar' => 'ليلى التجارية', 'status' => 'نشطة']);
        $task = Task::create(['title' => 'تُحذف', 'status' => 'جديدة']);
        $ask = Approval::create(['title' => 'طلب', 'type' => 'عام', 'status' => 'معلق', 'requested_by' => $this->viewer->id, 'approver_id' => $u->id]);

        $still = hub_notify($u->id, 'assign', 'باقية');
        $read = hub_notify($u->id, 'assign', 'قُرئت');
        $gone = hub_notify($u->id, 'assign', 'حُذفت', 'tasks', $task->id);
        $decided = hub_notify($u->id, 'approval', 'طلبٌ بانتظارك', 'approvals', $ask->id);
        $mine = hub_notify($this->viewer->id, 'approval', 'حُسم طلبُك', 'approvals', $ask->id);
        AlertFindings::raise('t:cleared', ['title' => 'تعافى ليلاً', 'severity' => 'high', 'company_id' => $company->id, 'recipients' => [$u->id]]);
        $alert = HubNotification::where('kind', 'alert')->where('user_id', $u->id)->orderBy('id')->firstOrFail();
        $this->device($this->viewer, 'tok-V');
        hub_notify($this->viewer->id, 'approval', 'حُسم طلبُك', 'approvals', $ask->id);

        $read->forceFill(['read' => true])->save();
        $task->delete();
        DB::table('approvals')->where('id', $ask->id)->update(['status' => 'معتمد', 'decided_at' => now()]);
        AlertFindings::settle('t:cleared');

        $this->morning();
        $this->deliver();
        $why = OutboxMessage::where('state', 'skipped')->pluck('error', 'notification_id');
        $this->assertSame('قرأها صاحبُها في الجرس', $why[$read->id]);
        $this->assertSame('حُذف ما كُتبت عنه', $why[$gone->id]);
        $this->assertSame('حُسم الطلب', $why[$decided->id]);
        $this->assertSame('زال سببُها', $why[$alert->id]);
        $this->assertCount(4, $why);
        $this->assertSame(['tok-A', 'tok-V'], collect($this->phone->sent)->pluck('token')->sort()->values()->all(), 'الباقيةُ لصاحبها، وخبرُ الحسم لمقدّم الطلب');
        $this->assertTrue(HubNotification::whereKey($gone->id)->exists(), 'والجرسُ يحملها كما هي');
        $this->assertSame('sent', OutboxMessage::where('notification_id', $still->id)->value('state'));
        $this->assertNull(OutboxMessage::where('notification_id', $mine->id)->value('state'), 'بلا جهازٍ وقتَها فلا دفعَ مؤجَّل');
    }

    /**
     * المؤجَّلُ يخرج بالشرط الذي يخرج به نهاراً: ما يحمل عنوانَ نوعه ورابطَه وحدهما لا يُسأل عن حقٍّ في نصٍّ لا يحمله،
     * بل عن قناةٍ أطفأها صاحبُها. وما يحمل نصَّه يُسأل عن حقِّه (`test_a_rule_message_…`).
     */
    public function test_a_held_message_leaves_by_the_rule_it_would_have_left_by_in_the_day(): void
    {
        $u = $this->employee;
        $this->device($u);
        $u->role->update(['matrix' => ['banks' => []] + $u->role->matrix]);
        $u->update(['notify_prefs' => ['tg' => '4242'], 'prefs' => ['channels' => ['work' => ['push', 'tg'], 'approval' => ['push', 'tg']]]]);
        $bank = BankAccount::create(['name' => 'صندوق', 'balance' => 1]);
        $tell = fn (string $kind) => hub_notify($u->id, $kind, 'حُدّث رصيدُ صندوقٍ لا يفتحه', 'banks', $bank->id);

        // نهاراً: الجرسُ يقنّع النصَّ، والدفعُ وتلجرامُه يخرجان بعنوان النوع ورابطه
        Carbon::setTestNow('2027-01-10 12:00:00');
        $n = $tell('assign');
        $this->assertNotSame((string) $n->text, hub_notification_text($u->fresh(), $n), 'المقدّمة: لا يرى الوحدة');
        $this->deliver();
        $this->assertSame([1, 1], [count($this->phone->sent), count($this->telegram())]);

        // وليلاً: يؤجَّلان ثم يخرجان كما خرجا، ولا نصَّ فيهما
        $this->quiet();
        Carbon::setTestNow('2027-01-10 23:30:00');
        $night = $tell('assign');
        $off = $tell('approval');
        $this->deliver();
        $this->assertSame([1, 1], [count($this->phone->sent), count($this->telegram())]);
        // وأطفأ في الليل قناتَي نوعٍ منهما
        $u->fresh()->update(['prefs' => ['channels' => ['work' => ['push', 'tg'], 'approval' => []]]]);
        $this->morning();
        $this->deliver();
        $this->assertSame([2, 2], [count($this->phone->sent), count($this->telegram())], 'ما يصله نهاراً يضيع ليلاً');
        $this->assertStringNotContainsString('رصيد', implode(' ', $this->telegram()));
        $rows = OutboxMessage::whereIn('notification_id', [$night->id, $off->id])->orderBy('channel')->get()->groupBy('notification_id');
        $this->assertSame([['push', 'sent', null], ['tg', 'sent', null]], $rows[$night->id]->map(fn ($m) => [$m->channel, $m->state, $m->error])->all());
        $why = 'أطفأ صاحبُها هذه القناة لهذا النوع';
        $this->assertSame([['push', 'skipped', $why], ['tg', 'skipped', $why]], $rows[$off->id]->map(fn ($m) => [$m->channel, $m->state, $m->error])->all());
    }

    public function test_a_rule_message_checks_its_condition_its_switch_and_the_readers_scope(): void
    {
        $this->quiet();
        $a = Company::create(['name_ar' => 'ليلى', 'status' => 'نشطة']);
        $b = Company::create(['name_ar' => 'برج', 'status' => 'نشطة']);
        $this->employee->update(['companies' => [$a->id], 'notify_prefs' => ['tg' => '4242']]);
        $this->seesBalances();
        $rows = [];
        foreach (['باقٍ', 'عولج', 'خرج من نطاقه'] as $name) $rows[$name] = BankAccount::create(['name' => $name, 'balance' => 1, 'min_bal' => 5, 'company_id' => $a->id]);
        $this->lowBankRule(['to_id' => $this->employee->id]);
        $off = $this->lowBankRule(['name' => 'قاعدةٌ ستُوقف', 'to_id' => $this->employee->id]);
        (new AlertEngine())->daily();
        $this->assertSame(6, OutboxMessage::where('channel', 'tg')->count());
        $this->deliver();

        $rows['عولج']->update(['balance' => 90]);
        DB::table('bank_accounts')->where('id', $rows['خرج من نطاقه']->id)->update(['company_id' => $b->id]);
        $off->update(['status' => 'متوقفة']);
        $this->morning();
        $this->deliver();

        $this->assertCount(1, $this->telegram());
        $this->assertStringContainsString('4242|', $this->telegram()[0]);
        $this->assertStringContainsString('باقٍ', $this->telegram()[0]);
        // وما خرج من شركاته يُقال قبل حال قاعدته: مرّةً لكلٍّ من القاعدتين
        $this->assertSame(['أُوقفت قاعدتُها' => 2, 'زال سببُها' => 1, 'لم يعد لصاحبها أن يراها' => 2],
            OutboxMessage::where('state', 'skipped')->orderBy('error')->pluck('error')->countBy()->sortKeys()->all());
    }

    /** نصُّ التنبيه يحمل ما في السجل: من سُحبت عنه الوحدةُ ليلاً لا يصله صباحاً، ولو بقي السجلُّ في شركاته */
    public function test_a_rule_message_does_not_reach_who_lost_the_module_overnight(): void
    {
        $this->quiet();
        $this->employee->update(['notify_prefs' => ['tg' => '4242']]);
        $this->seesBalances();
        BankAccount::create(['name' => 'صندوق', 'balance' => 1, 'min_bal' => 5]);
        $this->lowBankRule(['to_id' => $this->employee->id]);
        (new AlertEngine())->daily();
        $this->deliver();
        $this->assertSame(1, OutboxMessage::where('channel', 'tg')->where('state', 'queued')->count(), 'المقدّمة: مؤجَّلةٌ له');

        $role = $this->employee->role;
        $role->update(['matrix' => ['banks' => []] + $role->matrix]);
        $this->morning();
        $this->deliver();
        $this->assertSame([], $this->telegram());
        $this->assertSame(['لم يعد لصاحبها أن يراها'], OutboxMessage::where('channel', 'tg')->pluck('error')->all());
    }

    /** تنبيهُ نافذةٍ انفتح ليلاً وتعافى قبل الصباح: لا يُدفع هو ولا خبرُ تعافيه. وما دُفع قبل الهدوء يُدفع تعافيه */
    public function test_a_window_alert_that_recovered_overnight_sends_nothing_unless_it_had_been_sent(): void
    {
        $this->quiet();
        $this->device($this->owner);
        AlertRule::create(['name' => 'فشل الدخول', 'mod' => '', 'field' => 'x', 'op' => 'يساوي', 'val' => '3', 'status' => 'مفعّلة',
            'source' => 'security.failed_logins', 'window_min' => 20, 'cooldown_min' => 60, 'severity' => 'high']);
        $burst = function (): void {
            foreach (range(1, 3) as $i) AuditEntry::create(['action' => 'دخول فاشل', 'name' => "u{$i}@x.local", 'created_at' => now()]);
            (new AlertEngine())->evaluate(['components' => []]);
        };
        $burst();
        Carbon::setTestNow('2027-01-11 00:30:00');
        (new AlertEngine())->evaluate(['components' => []]);
        $this->assertStringContainsString('تعافت', (string) HubNotification::orderByDesc('created_at')->value('text'));
        $this->morning();
        $this->deliver();
        $this->assertCount(0, $this->phone->sent);
        $this->assertSame(['زال سببُها'], OutboxMessage::where('channel', 'push')->distinct()->pluck('error')->all());

        Carbon::setTestNow('2027-01-11 21:50:00');
        $burst();
        $sent = count($this->phone->sent);
        $this->assertGreaterThan(0, $sent);
        Carbon::setTestNow('2027-01-11 23:00:00');
        (new AlertEngine())->evaluate(['components' => []]);
        $this->assertCount($sent, $this->phone->sent);
        Carbon::setTestNow('2027-01-12 07:02:00');
        $this->deliver();
        $this->assertGreaterThan($sent, count($this->phone->sent));
    }

    public function test_a_closed_account_gets_nothing_in_the_morning(): void
    {
        $this->quiet();
        $this->device($this->employee);
        hub_notify($this->employee->id, 'assign', 'مهمّة');
        $this->employee->update(['status' => User::STATUS_SUSPENDED]);
        $this->morning();
        $this->deliver();
        $this->assertCount(0, $this->phone->sent);
        $this->assertSame('حسابُ صاحبها غيرُ نشط', OutboxMessage::orderBy('id')->value('error'));
    }
}
