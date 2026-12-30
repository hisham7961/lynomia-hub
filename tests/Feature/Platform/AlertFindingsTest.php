<?php

namespace Tests\Feature\Platform;

use App\Models\AlertRule;
use App\Models\Company;
use App\Models\HubNotification;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\ActionCenter;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\AlertFindings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** تنبيهاتُ المحرّكات: صفٌّ واحدٌ لكل مفتاح، وإشعارٌ واحدٌ لكل شخصٍ في الوقوع، وعزلٌ بين الشركات في كلّ قارئ. */
class AlertFindingsTest extends TestCase
{
    private Company $a;
    private Company $b;
    private Project $pa;
    private Project $pb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'ألف']);
        $this->b = Company::create(['name_ar' => 'باء']);
        $this->pa = Project::create(['name' => 'مشروع ألف', 'status' => 'قيد التنفيذ', 'company_id' => $this->a->id]);
        $this->pb = Project::create(['name' => 'مشروع باء', 'status' => 'قيد التنفيذ', 'company_id' => $this->b->id]);
    }

    private function person(string $mail, array $companies = [], array $matrix = ['projects' => ['v' => 1]], array $more = []): User
    {
        $role = Role::create(['name' => $mail, 'scope' => 'all', 'flags' => ['monitor' => 1], 'matrix' => $matrix] + $more);

        return User::create(['name' => $mail, 'email' => $mail, 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'companies' => $companies, 'password_changed_at' => now()]);
    }

    private function finding(array $over = []): array
    {
        return $over + ['module' => 'projects', 'record_id' => $this->pa->id, 'company_id' => $this->a->id,
            'severity' => 'high', 'title' => 'هبط هامشُ المشروع', 'body' => 'من ٣٠٪ إلى ١٢٪', 'recipients' => []];
    }

    private function row(string $key): object
    {
        return DB::table('alert_instances')->where('dedup_key', $key)->first();
    }

    private function bells(User $u): int
    {
        return HubNotification::where('user_id', $u->id)->where('kind', 'alert')->count();
    }

    public function test_the_second_raise_updates_and_tells_nobody_twice(): void
    {
        $u = $this->person('u@test.local', [$this->a->id]);
        $f = $this->finding(['recipients' => [$u->id, $u->id]]);

        $one = AlertEngine::raise('sales:margin:1', $f);
        $this->assertSame('raised', $one['outcome']);
        $this->assertSame([(string) $u->id], $one['notified']);

        $two = AlertEngine::raise('sales:margin:1', ['title' => 'هبط أكثر', 'severity' => 'critical'] + $f);
        $this->assertSame(['updated', []], [$two['outcome'], $two['notified']]);

        $this->assertSame(1, DB::table('alert_instances')->count());
        $r = $this->row('sales:margin:1');
        $this->assertSame(['هبط أكثر', 'critical', 2], [$r->title, $r->severity, (int) $r->count]);
        $this->assertSame([(string) $this->a->id, 'projects', (string) $this->pa->id],
            [(string) $r->company_id, $r->module, (string) $r->record_id]);
        $this->assertSame(1, $this->bells($u));

        // ومن أُضيف لاحقاً يُبلَّغ مرّته وحدَه
        $late = $this->person('late@test.local', [$this->a->id]);
        $this->assertSame([(string) $late->id],
            AlertEngine::raise('sales:margin:1', ['recipients' => [$u->id, $late->id]] + $f)['notified']);
        $this->assertSame([1, 1], [$this->bells($u), $this->bells($late)]);
    }

    public function test_reopening_follows_the_stated_window(): void
    {
        $u = $this->person('u@test.local', [$this->a->id]);
        $f = $this->finding(['recipients' => [$u->id]]);
        AlertEngine::raise('k:1', $f);
        $this->assertTrue(AlertEngine::settle('k:1'));
        $this->assertFalse(AlertEngine::settle('k:1'), 'المُغلقُ لا يُغلق مرّتين');
        $this->assertFalse(AlertEngine::settle('k:none'));
        $this->assertSame('resolved', $this->row('k:1')->status);

        $this->travel(60)->minutes();
        $this->assertSame('reopened', AlertEngine::raise('k:1', $f)['outcome']);
        $this->assertSame(1, $this->bells($u), 'تذبذبٌ ضمن النافذة طرق الجرسَ ثانيةً');
        $this->assertSame(1, (int) $this->row('k:1')->episode);

        AlertEngine::settle('k:1');
        $this->travel(AlertFindings::REOPEN_AFTER_MIN + 1)->minutes();
        $this->assertSame('raised', AlertEngine::raise('k:1', $f)['outcome']);
        $this->assertSame(2, $this->bells($u), 'وقوعٌ جديدٌ بعد النافذة يُبلَّغ');
        $this->assertSame([2, 1], [(int) $this->row('k:1')->episode, (int) $this->row('k:1')->count]);
        $this->assertSame(1, DB::table('alert_instances')->count());
    }

    public function test_an_acknowledged_alert_keeps_counting_in_silence(): void
    {
        $u = $this->person('u@test.local', [$this->a->id]);
        AlertEngine::raise('k:2', $this->finding());
        $this->actingAs($this->owner)->post('/admin/alerts/' . $this->row('k:2')->id . '/ack')->assertRedirect();
        $this->assertSame('acknowledged', $this->row('k:2')->status);

        $this->assertSame([], AlertEngine::raise('k:2', $this->finding(['recipients' => [$u->id]]))['notified']);
        $this->assertSame([2, 'acknowledged'], [(int) $this->row('k:2')->count, $this->row('k:2')->status]);

        // وعودتُه ضمن النافذة لا تمحو الإقرار، وبعدها تمحوه
        AlertEngine::settle('k:2');
        AlertEngine::raise('k:2', $this->finding());
        $this->assertSame('acknowledged', $this->row('k:2')->status);
        AlertEngine::settle('k:2');
        $this->travel(2)->days();
        AlertEngine::raise('k:2', $this->finding());
        $this->assertSame('triggered', $this->row('k:2')->status);
        $this->assertNull($this->row('k:2')->acknowledged_at);
    }

    /** كلُّ مستلمٍ يُفحص لحظةَ الإرسال: وحدتُه وشركتُه ونطاقُه وحالةُ حسابه وحقولُه */
    public function test_each_recipient_is_checked_before_being_told(): void
    {
        $ok = $this->person('ok@test.local', [$this->a->id]);
        $wide = $this->person('wide@test.local');
        $otherCo = $this->person('b@test.local', [$this->b->id]);
        $noModule = $this->person('nomod@test.local', [$this->a->id], ['tasks' => ['v' => 1]]);
        $projOnly = $this->person('proj@test.local', [], ['projects' => ['v' => 1]], ['scope' => 'proj']);
        $off = $this->person('off@test.local', [$this->a->id]);
        $off->forceFill(['status' => 'موقوف'])->save();
        $hidden = $this->person('hid@test.local', [$this->a->id], ['projects' => ['v' => 1]],
            ['field_rules' => ['projects' => ['budget' => 'hide']]]);
        $hidden->role->forceFill(['matrix' => ['projects' => ['v' => 1, 'fieldsec' => 1]]])->save();
        $ok->role->forceFill(['matrix' => ['projects' => ['v' => 1, 'fieldsec' => 1]]])->save();
        $wide->role->forceFill(['matrix' => ['projects' => ['v' => 1, 'fieldsec' => 1]]])->save();

        $all = [$ok, $wide, $otherCo, $noModule, $projOnly, $off, $hidden];
        $res = AlertEngine::raise('k:3', $this->finding(['fields' => ['budget'],
            'recipients' => [...array_map(fn ($u) => $u->id, $all), 'not-a-user']]));
        $this->assertEqualsCanonicalizing([(string) $ok->id, (string) $wide->id], $res['notified']);

        // بلا سجلٍّ ولا شركة: شأنٌ عامٌّ لا يبلغ المعزول
        $res = AlertEngine::raise('k:4', ['title' => 'عام', 'recipients' => [$ok->id, $wide->id]]);
        $this->assertSame([(string) $wide->id], $res['notified']);
    }

    public function test_the_company_comes_from_the_record_when_the_engine_omits_it(): void
    {
        $b = $this->person('b@test.local', [$this->b->id]);
        $f = $this->finding(['company_id' => null, 'recipients' => [$b->id]]);
        $this->assertSame([], AlertEngine::raise('k:5', $f)['notified']);
        $this->assertSame((string) $this->a->id, (string) $this->row('k:5')->company_id);
    }

    // ── القرّاء ──

    public function test_the_alert_centre_and_its_counters_are_scoped_by_company(): void
    {
        AlertEngine::raise('c:a', $this->finding(['title' => 'تنبيهُ-ألف', 'severity' => 'critical']));
        AlertEngine::raise('c:b', ['title' => 'تنبيهُ-باء', 'severity' => 'critical', 'module' => 'projects',
            'record_id' => $this->pb->id, 'company_id' => $this->b->id]);
        AlertEngine::raise('c:none', ['title' => 'تنبيهٌ-بلا-شركة', 'severity' => 'critical']);
        AlertEngine::raise('c:co', ['title' => 'شركةُ-باء-كلُّها', 'severity' => 'critical', 'company_id' => $this->b->id]);

        $ua = $this->person('a@test.local', [$this->a->id]);
        $html = $this->actingAs($ua)->get(route('alerts.center'))->assertOk()
            ->assertSee('تنبيهُ-ألف')->assertDontSee('تنبيهُ-باء')->assertDontSee('تنبيهٌ-بلا-شركة')->assertDontSee('شركةُ-باء-كلُّها');
        $this->assertSame(['triggered' => 1, 'acknowledged' => 0, 'critical' => 1, 'resolved7' => 0], $html->viewData('kpi'));

        $wide = $this->person('w@test.local');
        $this->assertSame(4, $this->actingAs($wide)->get(route('alerts.center'))->assertSee('تنبيهُ-باء')->viewData('kpi')['triggered']);

        // ومن لا يرى الوحدة لا يقرأ تنبيهَها ولو كان مراقباً
        $noModule = $this->person('n@test.local', [], ['tasks' => ['v' => 1]]);
        $this->actingAs($noModule)->get(route('alerts.center'))->assertOk()
            ->assertDontSee('تنبيهُ-ألف')->assertDontSee('تنبيهُ-باء')->assertSee('تنبيهٌ-بلا-شركة');

        $this->actingAs($ua);
        $titles = collect(ActionCenter::signals()['visible'])->pluck('title')->implode(' ');
        $this->assertStringContainsString('تنبيهُ-ألف', $titles);
        $this->assertStringNotContainsString('باء', $titles, 'مركزُ الإجراءات يسرّب تنبيهَ شركةٍ أخرى');
    }

    /** تنبيهاتُ القواعد القائمة (بلا شركة) تبقى كما كانت لمن كان يراها */
    public function test_rule_alerts_without_a_company_stay_visible(): void
    {
        $rule = AlertRule::create(['name' => 'قاعدة', 'mod' => 'projects', 'field' => 'status', 'op' => 'يساوي']);
        DB::table('alert_instances')->insert(['rule_id' => $rule->id, 'dedup_key' => 'alert:x:1', 'title' => 'فشلُ-دخول',
            'status' => 'triggered', 'severity' => 'high', 'first_at' => now(), 'last_at' => now(), 'count' => 1]);
        $this->actingAs($this->person('a@test.local', [$this->a->id]))->get(route('alerts.center'))->assertSee('فشلُ-دخول');
    }

    public function test_a_hidden_field_value_is_not_read_from_the_alert(): void
    {
        AlertEngine::raise('m:1', $this->finding(['title' => 'الميزانية 918273 تجاوزت', 'body' => 'الميزانية 918273', 'fields' => ['budget']]));
        $u = $this->person('h@test.local', [$this->a->id]);   // بلا fieldsec: الميزانيةُ محجوبة
        $html = $this->actingAs($u)->get(route('alerts.center'))->assertOk()->assertSee('حقلٌ محجوبٌ عنك')->getContent();
        $this->assertMaskedValueAbsent($html, '918273');
        $this->assertStringNotContainsString('918273', json_encode(ActionCenter::signals(), JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->owner)->get(route('alerts.center'))->assertSee('918273');
    }

    // ── الرابطُ والمفتاح ──

    public function test_the_bell_opens_the_internal_link_and_never_an_outside_one(): void
    {
        $u = $this->person('u@test.local', [$this->a->id]);
        AlertEngine::raise('l:1', ['title' => 'هبوط', 'company_id' => $this->a->id, 'link' => '/sales/board?m=1', 'recipients' => [$u->id]]);
        $n = HubNotification::where('user_id', $u->id)->orderBy('id')->firstOrFail();
        $this->assertSame(url('/sales/board?m=1'), NotificationLink::webUrl($n));

        foreach (['https://evil.test/x', '//evil.test', '/\\evil.test', 'javascript:alert(1)'] as $i => $bad) {
            AlertEngine::raise("l:bad{$i}", ['title' => 'x', 'link' => $bad]);
            $this->assertNull($this->row("l:bad{$i}")->link, $bad);
        }
    }

    public function test_long_keys_stay_distinct_and_rule_keys_are_refused(): void
    {
        $long = str_repeat('k', 200);
        AlertEngine::raise($long . 'a', ['title' => 'أ']);
        AlertEngine::raise($long . 'b', ['title' => 'ب']);
        $this->assertSame(2, DB::table('alert_instances')->count());
        $this->assertTrue(AlertEngine::settle($long . 'a'));

        $this->expectException(\InvalidArgumentException::class);
        AlertEngine::raise('alert:security.denials:1', ['title' => 'x']);
    }

    /** رافعٌ آخر سبق بين القراءة والكتابة: الصفُّ واحدٌ والوقوعُ واحد */
    public function test_a_rival_that_inserted_first_does_not_make_a_second_row(): void
    {
        $u = $this->person('u@test.local', [$this->a->id]);
        $fired = false;
        DB::listen(function ($q) use (&$fired, $u) {
            if ($fired || ! str_contains($q->sql, 'exists') || ! str_contains($q->sql, 'alert_instances')) return;
            $fired = true;
            AlertEngine::raise('r:1', $this->finding(['recipients' => [$u->id]]));
        });
        $res = AlertEngine::raise('r:1', $this->finding(['recipients' => [$u->id]]));
        $this->assertTrue($fired);
        $this->assertSame('updated', $res['outcome']);
        $this->assertSame([1, 1], [DB::table('alert_instances')->count(), $this->bells($u)]);
    }
}
