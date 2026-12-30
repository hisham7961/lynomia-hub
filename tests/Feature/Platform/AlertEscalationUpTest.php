<?php

namespace Tests\Feature\Platform;

use App\Models\AlertRule;
use App\Models\AuditEntry;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Employee;
use App\Models\HubNotification;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **التصعيد** (D-044): مرّةً في النوبة لا كلَّ دورة، ولا يقع بعد زوال السبب. وما يرفعه محرّكٌ يصعد إلى مدير
 * من أُبلغ به إن لم يُقرّ به أحد، بإعدادٍ مطفأ افتراضاً، ولا يبلغ إلا من يحقّ له أن يراه.
 */
class AlertEscalationUpTest extends TestCase
{
    use InteractsWithMobileAuth;
    use MirrorFixture;

    private const SEES = ['matrix' => ['projects' => ['v' => 1]]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        Carbon::setTestNow('2027-01-10 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rule(int $every = 1): AlertRule
    {
        return AlertRule::create(['name' => 'رصيد تحت الحد', 'mod' => 'banks', 'field' => 'balance', 'op' => 'أصغر من عمود', 'val' => 'minBal',
            'chan' => 'داخل النظام', 'every' => $every, 'status' => 'مفعّلة']);
    }

    /** @return array{texts: list<string>, outbox: int} ما أنتجته دورةٌ واحدة */
    private function cycle(AlertRule $rule): array
    {
        $had = HubNotification::where('kind', 'rule:' . $rule->id)->pluck('id')->all();
        $out = DB::table('outbox')->where('kind', 'rule:' . $rule->id)->count();
        (new AlertEngine())->daily();

        return ['texts' => HubNotification::where('kind', 'rule:' . $rule->id)->whereNotIn('id', $had)->orderBy('id')->pluck('text')->all(),
            'outbox' => DB::table('outbox')->where('kind', 'rule:' . $rule->id)->count() - $out];
    }

    // ── قواعدُ الحقول ──

    public function test_a_rule_that_stays_true_escalates_once_and_then_only_reminds(): void
    {
        $bank = BankAccount::create(['name' => 'صندوق مكشوف', 'balance' => 100, 'min_bal' => 500]);
        $rule = $this->rule();
        $escalations = $reminders = 0;
        foreach (range(1, 12) as $day) {
            $got = $this->cycle($rule);
            foreach ($got['texts'] as $t) str_contains($t, '🔺') ? $escalations++ : $reminders++;
            $this->assertSame(str_contains(implode(' ', $got['texts']), '🔺') ? 2 : 0, $got['outbox'], "اليوم {$day}: القنواتُ لا تُفرض إلا مع التصعيد");
            Carbon::setTestNow(now()->addDays(1)->addMinute());
        }
        $this->assertSame(1, $escalations, 'تكرّر التصعيدُ في النوبة الواحدة');
        $this->assertGreaterThanOrEqual(4, $reminders, 'والتذكيرُ يبقى بدوريّته');

        // زال السببُ فلا تصعيدَ ولا تذكير
        $bank->forceFill(['balance' => 900])->save();
        $this->assertSame(['texts' => [], 'outbox' => 0], $this->cycle($rule));

        // وعادت بعد انقطاع: نوبةٌ جديدةٌ تصعد مرّتها
        Carbon::setTestNow(now()->addDays(20));
        $bank->forceFill(['balance' => 100])->save();
        $again = 0;
        foreach (range(1, 9) as $day) {
            foreach ($this->cycle($rule)['texts'] as $t) $again += str_contains($t, '🔺') ? 1 : 0;
            Carbon::setTestNow(now()->addDays(1)->addMinute());
        }
        $this->assertSame(1, $again, 'نوبةٌ جديدةٌ لم تصعد مرّتها، أو صعدت أكثر');
    }

    /** تذكيراتٌ حملت خبرَ التصعيد: تقليمُ القديم لا يعيده */
    public function test_pruning_old_bells_does_not_bring_the_escalation_back(): void
    {
        BankAccount::create(['name' => 'صندوق مكشوف', 'balance' => 100, 'min_bal' => 500]);
        $rule = $this->rule();
        $texts = [];
        foreach (range(1, 14) as $day) {
            $texts = [...$texts, ...$this->cycle($rule)['texts']];
            HubNotification::where('kind', 'rule:' . $rule->id)->where('created_at', '<', now()->subDays(3))->delete();
            Carbon::setTestNow(now()->addDay());
        }
        $this->assertCount(1, array_filter($texts, fn (string $t) => str_contains($t, '🔺')));
        $this->assertStringContainsString('وصُعّد من قبل', (string) end($texts));
    }

    /** نوبةٌ صُعّدت قبل الهجرة لا تصعد بعدها، وعودةٌ بعد حلٍّ لا تُوسم مزمنة */
    public function test_an_old_episode_is_read_as_it_was(): void
    {
        $bank = BankAccount::create(['name' => 'صندوق', 'balance' => 100, 'min_bal' => 500]);
        $rule = $this->rule();
        $bell = fn (int $ago, string $text) => HubNotification::create(['user_id' => $this->owner->id, 'kind' => 'rule:' . $rule->id, 'text' => $text,
            'module' => 'banks', 'record_id' => $bank->id, 'read' => true, 'created_at' => now()->subDays($ago)]);
        foreach ([8 => 'رصيد', 6 => 'رصيد', 4 => '🔺 مُتصاعد (لم يُعالَج منذ 4 يوماً): رصيد', 2 => '🔺 مُتصاعد (لم يُعالَج منذ 6 يوماً): رصيد'] as $ago => $text) $bell($ago, $text);
        $this->migrateAgain();
        $this->assertStringNotContainsString('🔺', implode(' ', $this->cycle($rule)['texts']));

        // والعودةُ بعد شهرٍ من تعديلٍ حلّها: أوّلُ إشعارٍ لا آخرُه
        HubNotification::query()->delete();
        $bell(30, 'رصيد');
        $bank->forceFill(['balance' => 90])->save();
        $got = $this->cycle($rule);
        $this->assertSame(0, $got['outbox'], 'عودةٌ طازجةٌ دُفعت عبر القنوات كأنها مزمنة');
        $this->assertStringNotContainsString('🔺', implode(' ', $got['texts']));
    }

    /** ما تفعله الهجرةُ بإشعاراتٍ كانت قبلها */
    private function migrateAgain(): void
    {
        HubNotification::query()->update(['escalated' => false]);
        (require database_path('migrations/2027_01_02_000304_add_escalation_to_alerts.php'))->up();
    }

    // ── تنبيهاتُ المحرّكات: إلى من فوق المُبلَّغ ──

    private function person(string $name, array $companies = [], array $role = self::SEES): User
    {
        $r = Role::create($role + ['name' => 'دور ' . $name, 'scope' => 'all', 'flags' => []] + self::SEES);

        return User::create(['name' => $name, 'email' => md5($name) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $r->id,
            'status' => 'نشط', 'companies' => $companies, 'password_changed_at' => now()]);
    }

    private function under(User $u, User $boss): void
    {
        Employee::create(['name' => $u->name, 'status' => 'نشط', 'user_id' => $u->id, 'manager_id' => $boss->id]);
    }

    /** @return array{co: Company, finding: array<string, mixed>} */
    private function matter(User ...$to): array
    {
        $co = Company::firstOrCreate(['name_ar' => 'ألف']);
        $p = Project::firstOrCreate(['name' => 'مشروع ألف'], ['status' => 'قيد التنفيذ', 'company_id' => $co->id]);

        return ['module' => 'projects', 'record_id' => $p->id, 'company_id' => $co->id, 'severity' => 'high', 'title' => 'هبط هامشُ المشروع',
            'body' => 'من ٣٠٪ إلى ١٢٪', 'fields' => ['budget'], 'recipients' => array_map(fn (User $u) => $u->id, $to)];
    }

    private function days(int $n): void
    {
        Carbon::setTestNow(now()->addDays($n)->subSeconds(5));   // الراصدُ لا يعود في الثانية نفسِها
    }

    /** @return list<string> */
    private function said(User $u): array
    {
        return HubNotification::where('user_id', $u->id)->orderBy('created_at')->orderBy('id')->pluck('text')->all();
    }

    private function alert(string $key = 'k:1'): object
    {
        return DB::table('alert_instances')->where('dedup_key', $key)->orderBy('id')->firstOrFail();
    }

    public function test_switched_off_nothing_climbs_and_acknowledging_stays_with_the_owner(): void
    {
        $boss = $this->person('مدير');
        $u = $this->person('موظف');
        $this->under($u, $boss);
        foreach (range(1, 6) as $_) {
            $this->assertSame([], AlertEngine::raise('k:1', ['fields' => []] + $this->matter($u))['escalated']);
            $this->days(2);
        }
        $this->assertSame([[1, 0], [null, null]], [[count($this->said($u)), count($this->said($boss))], [$this->alert()->unanswered_since, $this->alert()->escalated_at]]);

        $n = HubNotification::where('user_id', $u->id)->orderBy('id')->firstOrFail();
        $this->actingAs($u)->get(route('notifications.index', ['n' => $n->id]))->assertOk()->assertDontSee('أتابعه');
        $this->post(route('notifications.acknowledge', $n->id))->assertForbidden();
        $this->assertSame('triggered', $this->alert()->status);
    }

    public function test_an_unanswered_alert_climbs_once_to_the_manager_of_who_was_told(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '48');
        [$boss, $other, $u] = [$this->person('مدير'), $this->person('زميل'), $this->person('موظف')];
        $this->under($u, $boss);
        $f = ['fields' => []] + $this->matter($u);
        AlertEngine::raise('k:1', $f);
        $this->days(1);
        $this->assertSame([], AlertEngine::raise('k:1', $f)['escalated'], 'قبل المهلة');
        $this->days(1);
        $this->assertSame([(string) $boss->id], AlertEngine::raise('k:1', $f)['escalated']);
        foreach (range(1, 4) as $_) {
            $this->days(2);
            $this->assertSame([], AlertEngine::raise('k:1', $f)['escalated'], 'صعد مرّتين في النوبة');
        }
        $this->assertSame([1, 1, 0], [count($this->said($u)), count($this->said($boss)), count($this->said($other))]);
        $this->assertStringContainsString('لم يُقرّ به أحدٌ منذ يومين وما زال قائماً: هبط هامشُ المشروع', $this->said($boss)[0]);
        $n = HubNotification::where('user_id', $boss->id)->orderBy('id')->firstOrFail();
        $this->assertTrue($n->escalated);
        $this->assertSame([(int) $this->alert()->id, 'projects', [(string) $boss->id]], [(int) $n->alert_id, $n->module, json_decode($this->alert()->escalated_to, true)]);

        // ويراه مركزُ التنبيهات
        $this->actingAs($this->owner)->get(route('alerts.center'))->assertOk()->assertSee('إلى: مدير');

        // ونوبةٌ جديدةٌ تصعد مرّتها
        AlertEngine::settle('k:1');
        $this->days(3);
        $this->assertSame(['raised', []], [($r = AlertEngine::raise('k:1', $f))['outcome'], $r['escalated']]);
        $this->assertNull($this->alert()->escalated_at);
        $this->days(2);
        $this->assertSame([(string) $boss->id], AlertEngine::raise('k:1', $f)['escalated']);
    }

    public function test_it_does_not_climb_when_the_cause_is_gone_or_somebody_took_it(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '48');
        [$boss, $u] = [$this->person('مدير'), $this->person('موظف')];
        $this->under($u, $boss);
        $f = ['fields' => []] + $this->matter($u);

        // زال ثم عاد في نوبته نفسِها: المهلةُ من عودته لا من أوّلها
        AlertEngine::raise('k:1', $f);
        $this->days(1);
        AlertEngine::settle('k:1');
        Carbon::setTestNow(now()->addHours(20));
        $this->assertSame('reopened', AlertEngine::raise('k:1', $f)['outcome']);
        Carbon::setTestNow(now()->addHours(30));
        $this->assertSame([], AlertEngine::raise('k:1', $f)['escalated'], 'حُسبت ساعاتٌ كان السببُ فيها زائلاً');
        $this->assertSame([], $this->said($boss));

        // أقرّ به من أُبلغ: لا يصعد، والعدّادُ يستمرّ
        $n = HubNotification::where('user_id', $u->id)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
        $this->actingAs($u)->get(route('notifications.index', ['n' => $n->id]))->assertOk()->assertSee('أتابعه');
        $this->post(route('notifications.acknowledge', $n->id))->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(['acknowledged', (string) $u->id], [$this->alert()->status, (string) $this->alert()->acknowledged_by]);
        $this->assertSame(1, AuditEntry::where('action', AlertFindings::ACKNOWLEDGED)->where('user_id', $u->id)->count());
        $this->get(route('notifications.index', ['n' => $n->id]))->assertOk()->assertSee('يتابعه موظف')->assertDontSee('أتابعه</button>', false);
        $this->days(5);
        $this->assertSame([], AlertEngine::raise('k:1', $f)['escalated']);
        $this->assertSame([], $this->said($boss));
    }

    /** لا يبلغ إلا من يحقّ له أن يرى التنبيهَ نفسَه، ولا يُختم ما لم يبلغ أحداً */
    public function test_only_someone_who_may_see_the_alert_is_told(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '24');
        $f = $this->matter();
        $co = (string) $f['company_id'];
        $budget = ['matrix' => ['projects' => ['v' => 1, 'fieldsec' => 1]]];
        $u = $this->person('موظف', [$co], $budget);
        $f['recipients'] = [$u->id];
        $boss = $this->person('مدير', [$co], $budget);
        $this->under($u, $boss);
        // لا يُرجع إلى معتمِدٍ لا يرى التنبيه
        $this->owner->forceFill(['status' => 'موقوف'])->save();
        $approver = $this->person('معتمدُ باء', [Company::create(['name_ar' => 'جيم'])->id], ['flags' => ['approve' => 1], 'matrix' => ['approvals' => ['v' => 1], 'projects' => ['v' => 1, 'fieldsec' => 1]]]);
        $this->assertContains((string) $approver->id, hub_approvers());

        $bad = [
            'شركةٌ أخرى' => fn () => $boss->forceFill(['companies' => [Company::create(['name_ar' => 'باء'])->id]])->save(),
            'بلا الوحدة' => fn () => $boss->role->forceFill(['matrix' => ['tasks' => ['v' => 1]]])->save(),
            'حقلٌ محجوب' => fn () => $boss->role->forceFill(['matrix' => ['projects' => ['v' => 1]]])->save(),
            'مشاريعُه وحدَها' => fn () => $boss->role->forceFill(['scope' => 'proj'])->save(),
            'موقوف' => fn () => $boss->forceFill(['status' => 'موقوف'])->save(),
        ];
        $i = 0;
        foreach ($bad as $why => $break) {
            $break();
            $key = 'k:' . ++$i;
            AlertEngine::raise($key, $f);
            $this->days(1);
            $this->assertSame([], AlertEngine::raise($key, $f)['escalated'], $why);
            $this->assertNull($this->alert($key)->escalated_at, "{$why}: خُتم وهو لم يبلغ أحداً");
            $boss->forceFill(['companies' => [$co], 'status' => 'نشط'])->save();
            $boss->role->forceFill(['scope' => 'all'] + $budget)->save();
            // ومتى صار له الحقُّ بلغه عند التأكيد التالي
            $this->days(1);
            $this->assertSame([(string) $boss->id], AlertEngine::raise($key, $f)['escalated'], $why);
        }
    }

    /** أُبلغ في نوبةٍ مضت وبقي إشعارُها عنده: لا يُقرّ بنوبةٍ لم يُبلَّغ بها */
    public function test_an_old_bell_does_not_acknowledge_a_new_episode(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '24');
        [$u, $next] = [$this->person('موظف'), $this->person('خلفُه')];
        AlertEngine::raise('k:1', ['fields' => []] + $this->matter($u));
        $n = HubNotification::where('user_id', $u->id)->orderBy('id')->firstOrFail();
        AlertEngine::settle('k:1');
        $this->days(3);
        AlertEngine::raise('k:1', ['fields' => []] + $this->matter($next));
        $this->actingAs($u)->get(route('notifications.index', ['n' => $n->id]))->assertOk()->assertDontSee('أتابعه');
        $this->post(route('notifications.acknowledge', $n->id))->assertForbidden();
        $this->assertSame('triggered', $this->alert()->status);
    }

    public function test_the_top_of_the_line_is_told_and_approvers_when_no_manager_is_known(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '24');
        [$top, $mid, $low] = [$this->person('أعلى'), $this->person('أوسط'), $this->person('أدنى')];
        $this->under($low, $mid);
        $this->under($mid, $top);
        $f = ['fields' => []] + $this->matter($low, $mid, $top);
        AlertEngine::raise('k:1', $f);
        $this->days(1);
        $this->assertSame([(string) $top->id], AlertEngine::raise('k:1', $f)['escalated'], 'أُبلغ كلُّ مديرٍ في السلسلة');

        // بلا مديرٍ معروف: المعتمدون
        $lone = $this->person('وحيد');
        $f = ['fields' => []] + $this->matter($lone);
        AlertEngine::raise('k:2', $f);
        $this->days(1);
        $this->assertSame([(string) $this->owner->id], AlertEngine::raise('k:2', $f)['escalated']);

        // المعتمدُ أُبلغ مع غيره: يُقال له إنّ أحداً لم يُقرّ. وأُبلغ وحدَه: لا أحدَ فوقه
        $f = ['fields' => []] + $this->matter($lone, $this->owner);
        AlertEngine::raise('k:3', $f);
        $this->days(1);
        $this->assertSame([(string) $this->owner->id], AlertEngine::raise('k:3', $f)['escalated']);
        $f = ['fields' => []] + $this->matter($this->owner);
        AlertEngine::raise('k:4', $f);
        $this->days(1);
        $this->assertSame([], AlertEngine::raise('k:4', $f)['escalated']);
        $this->assertNull($this->alert('k:4')->escalated_at);
    }

    public function test_what_was_open_before_it_was_switched_on_stays_as_it_was(): void
    {
        [$boss, $u] = [$this->person('مدير'), $this->person('موظف')];
        $this->under($u, $boss);
        $f = ['fields' => []] + $this->matter($u);
        AlertEngine::raise('k:1', $f);
        $this->days(10);
        $this->hubSetting('notify.escalate_up_hours', '24');
        foreach (range(1, 3) as $_) {
            $this->assertSame([], AlertEngine::raise('k:1', $f)['escalated']);
            $this->days(2);
        }
        $this->assertSame([], $this->said($boss));

        // ومن أُطفئ بعد أن بدأ عدُّه لا يصعد
        AlertEngine::raise('k:2', $f);
        $this->hubSetting('notify.escalate_up_hours', '0');
        $this->days(3);
        $this->assertSame([], AlertEngine::raise('k:2', $f)['escalated']);
    }

    // ── القواعد ──

    public function test_a_window_rule_climbs_to_a_manager_who_opens_the_alert_centre(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '1');
        $this->hubSetting('security.lockdown', '1');
        [$boss, $u] = [$this->person('مدير', [], ['flags' => ['monitor' => 1]]), $this->person('مناوب', [], ['flags' => ['monitor' => 1]])];
        $this->under($u, $boss);
        $rule = AlertRule::create(['name' => 'قفل', 'mod' => '', 'field' => 'x', 'op' => 'يساوي', 'status' => 'مفعّلة', 'source' => 'security.lockdown',
            'to_id' => $u->id, 'cooldown_min' => 1000, 'severity' => 'حرج']);
        $run = fn () => (new AlertEngine())->evaluate(['components' => []]);
        $run();
        Carbon::setTestNow(now()->addMinutes(30));
        $run();
        $this->assertSame([], $this->said($boss));
        Carbon::setTestNow(now()->addMinutes(30));
        foreach (range(1, 3) as $_) $run();
        $this->assertCount(1, $this->said($boss));
        $this->assertStringContainsString('منذ ساعة واحدة', $this->said($boss)[0]);
        $this->assertCount(1, $this->said($u));

        // ولا يُقرّ به غيرُ المالك: إقرارُه يُسكت جرسَ الأمن عن الجميع
        $n = HubNotification::where('user_id', $u->id)->orderBy('id')->firstOrFail();
        $this->hubSetting('security.lockdown', '0');   // والقفلُ يصدّ غيرَ المالك عن كلِّ صفحة
        $this->actingAs($u)->post(route('notifications.acknowledge', $n->id))->assertForbidden();

        // زال ثم عاد: نوبةٌ جديدة، ومديرٌ لا يفتح المركزَ لا يبلغه، ويُرجع إلى المعتمدين
        $run();
        $boss->role->forceFill(['flags' => []])->save();
        $this->hubSetting('security.lockdown', '1');
        $run();
        Carbon::setTestNow(now()->addHours(2));
        $run();
        $this->assertCount(1, $this->said($boss));
        $this->assertSame([(string) $this->owner->id], json_decode(DB::table('alert_instances')->where('rule_id', $rule->id)->value('escalated_to'), true));
    }

    /** مقيّمٌ آخر صعّد بين القراءة والقفل: لا يُبلَّغ المديرُ مرّتين */
    public function test_a_rival_evaluation_that_climbed_first_is_seen(): void
    {
        $this->hubSetting('notify.escalate_up_hours', '1');
        [$boss, $u] = [$this->person('مدير', [], ['flags' => ['monitor' => 1]]), $this->person('مناوب', [], ['flags' => ['monitor' => 1]])];
        $this->under($u, $boss);
        AlertRule::create(['name' => 'مجدولة', 'mod' => '', 'field' => 'x', 'op' => 'يساوي', 'status' => 'مفعّلة', 'source' => 'security.lockdown', 'to_id' => $u->id, 'cooldown_min' => 1000]);
        $this->hubSetting('security.lockdown', '1');
        $run = fn () => (new AlertEngine())->evaluate(['components' => []]);
        $run();
        Carbon::setTestNow(now()->addHours(2));
        $fired = false;
        DB::listen(function ($q) use (&$fired) {
            if ($fired || ! str_contains($q->sql, 'alert_instances') || ! str_starts_with($q->sql, 'select *')) return;
            $fired = true;
            DB::table('alert_instances')->update(['escalated_at' => now()]);
        });
        $run();
        $this->assertTrue($fired);
        $this->assertSame([], $this->said($boss));
    }

    public function test_a_daily_rule_reaches_the_manager_only_when_switched_on_and_entitled(): void
    {
        $banks = ['matrix' => ['banks' => ['v' => 1, 'fieldsec' => 1]]];
        [$boss, $u] = [$this->person('مدير', [], $banks), $this->person('محاسب', [], $banks)];
        $this->under($u, $boss);
        BankAccount::create(['name' => 'صندوق مكشوف', 'balance' => 100, 'min_bal' => 500]);
        $grow = function (AlertRule $rule) use ($u) {
            $rule->forceFill(['to_id' => $u->id])->save();
            foreach (range(1, 6) as $_) {
                $this->cycle($rule);
                Carbon::setTestNow(now()->addDay());
            }
        };
        $grow($this->rule());
        $this->assertSame([], $this->said($boss), 'بلغ المديرَ والإعدادُ مطفأ');

        $this->hubSetting('notify.escalate_up_hours', '24');
        AlertRule::query()->update(['status' => 'موقوفة']);
        $grow($this->rule());
        $this->assertCount(1, $this->said($boss));
        $this->assertStringContainsString('🔺', $this->said($boss)[0]);

        // والصندوقُ لشركةٍ خارج نطاقه
        BankAccount::query()->update(['company_id' => Company::create(['name_ar' => 'ألف'])->id]);
        $boss->forceFill(['companies' => [Company::create(['name_ar' => 'باء'])->id]])->save();
        AlertRule::query()->update(['status' => 'موقوفة']);
        $grow($this->rule());
        $this->assertCount(1, $this->said($boss), 'أُبلغ بسجلِّ شركةٍ لا يراها');

        $boss->forceFill(['companies' => []])->save();
        $boss->role->forceFill(['matrix' => ['banks' => ['v' => 1]]])->save();   // الرصيدُ محجوبٌ عنه
        $this->assertSame('hide', hub_field_mode($boss->fresh(), 'banks', 'balance'));
        AlertRule::query()->update(['status' => 'موقوفة']);
        $grow($this->rule());
        $this->assertCount(1, $this->said($boss), 'أُبلغ بحقلٍ محجوبٍ عنه');
    }

    /** المبيعات: راصدُها الحقيقيّ، ومن حُجبت عنه أرقامُها لا يبلغه تصعيدُها ولو كان المدير */
    public function test_the_sales_watch_climbs_to_who_reads_sales(): void
    {
        Carbon::setTestNow('2026-09-15 08:10:00');
        Currency::flush();
        $this->co = $this->company('شركة ألف');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        CompanyFeatures::set($this->owner, SalesWatch::FEATURE, $this->co->id, true, 'تجربة');
        $this->hubSetting('notify.escalate_up_hours', '24');
        $this->product(11, 'كريم الشمس');
        $this->order('2026-08-01', [[11, '1000']]);
        $this->order('2026-09-01', [[11, '600']]);
        $u = $this->reader([$this->co->id], ['fin' => ['v' => 1]]);
        $boss = $this->reader([$this->co->id], ['fin' => ['v' => 1]]);
        $blind = $this->person('مديرٌ بلا مبيعات', [$this->co->id], ['matrix' => ['fin' => ['v' => 1]], 'field_rules' => ['fin' => ['total' => 'hide']]]);   // المبالغُ محجوبةٌ عنه
        $this->under($u, $blind);
        $this->under($boss, $blind);
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->days(1);
        SalesWatch::check($this->co->id);
        $this->assertSame([], $this->said($blind));
        $this->assertSame([(string) $this->owner->id], json_decode($this->alert(SalesWatch::key($this->co->id))->escalated_to, true), 'لا مديرَ يحقّ له: المعتمدون ممّن يقرؤون المبيعات');

        // ومديرٌ يقرؤها يبلغه، وقد كان بين من أُبلغ أوّلاً
        Employee::query()->where('user_id', $u->id)->update(['manager_id' => $boss->id]);
        AlertEngine::settle(SalesWatch::key($this->co->id));
        $this->days(8);
        $this->order('2026-09-20', [[11, '10']]);
        $this->assertSame('raised', SalesWatch::check($this->co->id)['outcome']);
        $this->days(1);
        SalesWatch::check($this->co->id);
        $this->assertSame([(string) $boss->id], json_decode($this->alert(SalesWatch::key($this->co->id))->escalated_to, true));
    }

    // ── الجوال ──

    public function test_the_phone_shows_the_standing_and_takes_the_acknowledgement(): void
    {
        [$boss, $u, $stranger] = [$this->person('مدير'), $this->person('موظف'), $this->person('غريب')];
        $this->under($u, $boss);
        $f = ['fields' => []] + $this->matter($u);
        AlertEngine::raise('k:0', $f);
        $list = fn (User $who): TestResponse => $this->getJson('/api/mobile/v1/notifications', $this->bearer($this->mobileLogin($who, 'd-' . substr(md5($who->id), 0, 12))['access_token']))->assertOk();
        $this->assertSame([false, null], [$list($u)->json('data.notifications.0.escalated'), $list($u)->json('data.notifications.0.alert')], 'مطفأً: كما كان');

        $this->hubSetting('notify.escalate_up_hours', '24');
        AlertEngine::raise('k:1', $f);
        $id = HubNotification::where('user_id', $u->id)->where('alert_id', $this->alert('k:1')->id)->value('id');
        $row = collect($list($u)->json('data.notifications'))->firstWhere('id', $id);
        $this->assertSame(['triggered', null, true], [$row['alert']['status'], $row['alert']['acknowledged_by'], $row['alert']['can_acknowledge']]);

        $as = fn (User $who) => $this->bearer($this->mobileLogin($who, 'd-' . substr(md5($who->id), 0, 12))['access_token']);
        $this->postJson("/api/mobile/v1/notifications/{$id}/acknowledge", [], $as($stranger))->assertNotFound();
        $this->postJson("/api/mobile/v1/notifications/{$id}/acknowledge", [], $as($u))->assertOk()
            ->assertJsonPath('data.alert.status', 'acknowledged')->assertJsonPath('data.alert.acknowledged_by', 'موظف')->assertJsonPath('data.alert.can_acknowledge', false);
        $this->postJson("/api/mobile/v1/notifications/{$id}/acknowledge", [], $as($u))->assertOk();
        $this->assertSame(1, AuditEntry::where('action', AlertFindings::ACKNOWLEDGED)->count());

        // وسُحب حقُّه بعد أن أُبلغ: لا يُقرّ ولا يُعرض عليه
        AlertEngine::raise('k:2', $f);
        $id = HubNotification::where('user_id', $u->id)->where('alert_id', $this->alert('k:2')->id)->value('id');
        $u->forceFill(['companies' => [Company::create(['name_ar' => 'باء'])->id]])->save();
        $row = collect($list($u)->json('data.notifications'))->firstWhere('id', $id);
        $this->assertFalse($row['alert']['can_acknowledge']);
        $this->postJson("/api/mobile/v1/notifications/{$id}/acknowledge", [], $as($u))->assertForbidden();
        $this->assertSame('triggered', $this->alert('k:2')->status);
    }
}
