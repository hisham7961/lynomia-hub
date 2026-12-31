<?php

namespace Tests\Feature\Platform;

use App\Models\AlertRule;
use App\Models\FinDocument;
use App\Models\Objective;
use App\Models\Role;
use App\Models\SignalState;
use App\Support\Insights\ActionCenter;
use App\Support\Insights\AttentionQueue;
use App\Support\Insights\OneCause;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\Health;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E-053: السببُ الواحد يُروى مرّةً واحدةً في كلِّ شاشةٍ ترتّب ما يحتاج تدخّلاً، ومن قاله معه مذكورٌ تحته.
 *
 * كانت سلسلةُ التدقيق المكسورة ثلاثةَ سطورٍ في صفٍّ واحد، والفاتورةُ المتأخّرة سطرين في الموجز نفسِه.
 */
class OneCauseOneLineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        // قرصُ من يشغّل الاختبار ومعالجُه وذاكرتُه سطورٌ في الصفّ: لا تُحسب
        foreach (['disk_warn', 'disk_crit', 'cpu_warn', 'cpu_crit', 'mem_warn', 'mem_crit', 'db_ms_warn'] as $limit) $this->hubSetting('ops.' . $limit, '1000000');
        $this->actingAs($this->owner);
    }

    /** كلُّ ما يشتعل معاً، كما تكتبه محرّكاتُه */
    private function everythingAtOnce(): void
    {
        $now = now();
        foreach (['أوّل', 'ثانٍ', 'ثالث'] as $a) hub_audit($a);
        DB::table('audits')->where('action', 'ثانٍ')->update(['action' => 'عُبث به']);
        DB::table('audit_verifications')->insert(['mode' => 'auto', 'started_at' => $now->copy()->subHours(2), 'finished_at' => $now->copy()->subHours(2),
            'duration_ms' => 900, 'result' => 'fail', 'checked_rows' => 400, 'mismatch_rows' => 0, 'first_bad_id' => 17, 'message' => 'قيدٌ لا تطابق بصمتُه محتواه']);
        $this->finding('audit_chain', 'سلسلة التدقيق لا تطابق بصمتها');
        $this->finding('default_pw', 'كلمة مرور المنصّب ما زالت حيّة');
        foreach (['a', 'b'] as $h) {
            DB::table('error_events')->insert(['id' => (string) Str::uuid(), 'hash' => str_repeat($h, 64), 'kind' => 'php', 'message' => 'انهيار ' . $h, 'file' => $h . '.php', 'line' => 1,
                'severity' => 'CRITICAL', 'status' => 'جديد', 'count' => 9, 'first_seen' => $now, 'last_seen' => $now]);
        }
        foreach (['alerts', 'digest'] as $job) $this->hubSetting('heartbeat.' . $job, $now->copy()->subDays(40)->toDateTimeString());
        $this->invoice('INV-LATE', 90);
        $this->invoice('INV-SOON', 5);
        Objective::create(['title' => 'إطلاق البوابة', 'status' => 'متعثر', 'level' => 'الشركة', 'due' => $now->copy()->subDays(3)->toDateString()]);
        foreach (['health.scheduler' => ['المجدولات', 'فحصُ النبض'], 'errors.critical_count' => ['الأخطاء']] as $source => $names) {
            foreach ($names as $name) {
                AlertRule::create(['name' => $name, 'mod' => '', 'field' => 'x', 'op' => 'يساوي', 'val' => '1', 'status' => 'مفعّلة', 'source' => $source, 'window_min' => 240, 'cooldown_min' => 60]);
            }
        }
        (new AlertEngine())->evaluate(Health::check());
    }

    private function finding(string $code, string $title): void
    {
        DB::table('security_findings')->insert(['id' => (string) Str::uuid(), 'code' => $code, 'entity_type' => 'org', 'entity_id' => '', 'severity' => 'critical',
            'title' => $title, 'description' => 'وصف', 'remediation' => 'عالجه', 'status' => 'open', 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function invoice(string $no, int $late, array $more = []): FinDocument
    {
        return FinDocument::create($more + ['kind' => 'فاتورة مبيعات', 'doc_no' => $no, 'partner' => 'شركة ' . $no, 'date' => now()->subDays($late + 30)->toDateString(),
            'due' => now()->subDays($late)->toDateString(), 'total' => 500, 'paid' => 0, 'currency' => 'د.ك', 'state' => 'مرسلة']);
    }

    /** @return list<array<string, mixed>> */
    private function visible(): array
    {
        return ActionCenter::signals(true)['visible'];
    }

    /** السطرُ الذي يقول هذا السبب، وهو واحدٌ لا غير */
    private function line(string $cause): array
    {
        $its = array_values(array_filter($this->visible(), fn ($m) => array_filter([$m, ...$m['also']], fn ($s) => in_array($cause, OneCause::causes($s), true)) !== []));
        $this->assertCount(1, $its, $cause . ' يُقال ' . count($its) . ' مرّات: ' . implode(' | ', array_column($its, 'title')));

        return $its[0];
    }

    /** @param  list<array<string, mixed>>  $matters */
    private function assertEachCauseOnce(array $matters, string $where): void
    {
        $told = [];
        foreach ($matters as $m) {
            foreach (array_unique(array_merge(...array_map(OneCause::causes(...), [$m, ...$m['also']]))) as $cause) {
                $this->assertArrayNotHasKey($cause, $told, "{$where}: «{$cause}» يقوله «{$m['title']}» و«" . ($told[$cause] ?? '') . '»');
                $told[$cause] = $m['title'];
            }
        }
        $this->assertNotSame([], $told, $where . ' خالٍ: لم يُختبر شيء');
    }

    public function test_كل_سبب_سطر_واحد_ومن_قاله_معه_تحته(): void
    {
        $this->everythingAtOnce();
        $this->assertEachCauseOnce($this->visible(), 'مركز التوصيات');

        $chain = $this->line('audit.chain');
        $this->assertSame('audit.chain', $chain['key']);
        $this->assertSame(['health.security', 'sec.finding:audit_chain'], $this->tellers($chain));
        $this->assertSame('حرج', $chain['sev']);

        // المجدولاتُ الواقفة: المكوّنُ الواحد، وتنبيهُ كلِّ مجدولةٍ من كلِّ قاعدة
        $jobs = $this->line('health.scheduler');
        $this->assertSame($jobs['key'], $this->line('scheduler.job:alerts')['key']);
        $this->assertCount(4, array_filter($jobs['also'], fn ($s) => $s['type'] === 'alert'), 'قاعدتان على مجدولتين');

        // تنبيهُ العدد يعدّ العطلين المذكورين: يُذكر تحت واحدٍ منهما، ولا يجمعهما
        $this->assertNotSame($this->line('error.critical:' . str_repeat('a', 64))['key'], $this->line('error.critical:' . str_repeat('b', 64))['key']);
        $this->assertStringStartsWith('error.critical:', $this->line('errors.critical_count')['key']);

        // والهدفُ الذي فات موعدُه: قالته الأهدافُ وقاله رادارُ المواعيد
        $goal = Objective::where('title', 'إطلاق البوابة')->value('id');
        $this->assertSame(['expiry:okrs:' . $goal . ':due'], $this->tellers($this->line('okr.' . $goal)));

        // ونتيجةٌ أمنيةٌ أخرى أمرٌ آخر وإن كانت في المركز نفسِه وبالشدّة نفسِها
        $this->assertSame([], $this->line('sec.finding:default_pw')['also']);
    }

    public function test_الأشد_أولاً_ولو_قاله_تنبيه_وحده(): void
    {
        $this->everythingAtOnce();
        $this->invoice('INV-NEXT', -3);   // لم يحن موعدُها: أخفُّ ممّا سواها
        DB::table('alert_instances')->insert(['rule_id' => null, 'dedup_key' => 'alert:security.lockdown', 'title' => 'قفلُ الطوارئ مرفوع', 'severity' => 'critical', 'status' => 'open']
            + Arr::except((array) DB::table('alert_instances')->orderBy('id')->first(), 'id'));
        $visible = $this->visible();
        $this->assertContains('🔔 قفلُ الطوارئ مرفوع', array_column($visible, 'title'));
        $ranks = array_map(OneCause::rank(...), $visible);
        $sorted = $ranks;
        rsort($sorted);
        $this->assertGreaterThan(1, count(array_unique($ranks)), 'شدّةٌ واحدة: لم يُختبر ترتيب');
        $this->assertSame($sorted, $ranks);
    }

    /** @return list<string> */
    private function tellers(array $matter): array
    {
        $keys = array_column($matter['also'], 'key');
        sort($keys);

        return $keys;
    }

    public function test_الفاتورة_المتأخرة_يتصدرها_من_يعرف_الباقي_وبشدة_أشدهم(): void
    {
        $doc = $this->invoice('INV-7', 5);
        $m = $this->line('fin:' . $doc->id . ':due');
        $this->assertSame('fin.overdue:' . $doc->id, $m['key']);
        $this->assertStringContainsString('500', $m['why'], 'من يعرف الباقيَ يتصدّر، لا رادارُ المواعيد');
        $this->assertSame(['expiry:fin:' . $doc->id . ':due'], $this->tellers($m));
        $this->assertSame('حرج', $m['sev'], 'رادارُ المواعيد يقولها حرجة، والسطرُ بشدّة أشدِّ من يقوله');

        // وفاتورتان متأخّرتان أمران، ولو كانتا لشركةٍ واحدة وفي يومٍ واحد
        $other = $this->invoice('INV-8', 5);
        $this->assertNotSame($m['key'], $this->line('fin:' . $other->id . ':due')['key']);
    }

    public function test_الشاشات_كلها_تقول_السبب_مرة(): void
    {
        $this->everythingAtOnce();
        $chain = $this->line('audit.chain');
        $late = $this->line('fin:' . FinDocument::where('doc_no', 'INV-LATE')->value('id') . ':due');

        foreach (['recs' => [$chain, $late], 'control.index' => [$chain, $late], 'ceo' => [$chain]] as $url => $matters) {
            $page = $this->get(route($url, ['fresh' => 1]))->assertOk()->getContent();
            foreach ($matters as $m) {
                $this->assertSame(1, substr_count($page, e($m['title']) . '<') + substr_count($page, e($m['title']) . "\n"), $url . ' يعيد «' . $m['title'] . '»');
                $this->assertStringContainsString('يقوله أيضاً', $page);
                foreach ($m['also'] as $s) $this->assertSame(1, substr_count($page, '>' . e($s['title']) . '</a>'), $url . ': من قاله معه ضاع أو تكرّر');
            }
        }

        // والموجزان: اليوميُّ نصٌّ، والأسبوعيُّ يقرأ الصفَّ نفسَه
        Artisan::call('hub:digest', ['--dry' => true]);
        $this->assertSame(1, substr_count(Artisan::output(), 'INV-LATE'), 'الموجزُ يقول الفاتورةَ مرّتين');
        $signals = app(\App\Support\Ai\Brief\BriefSections::class)->read($this->owner)['signals'];
        $this->assertNotSame([], $signals);
        $this->assertEachCauseOnce($signals, 'الموجزُ التنفيذيّ');
    }

    public function test_لوحة_المالك_لا_تعيد_في_أعلاها_ما_تقوله_في_أسفلها(): void
    {
        $this->invoice('INV-LATE', 90);
        $page = $this->get(route('ceo', ['fresh' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('INV-LATE', $page, 'الفاتورةُ في «أعلى المستحقات»');
        $this->assertStringNotContainsString('مستحق متأخر: شركة INV-LATE', $page);

        // وما تجاوز الستّةَ الظاهرين هناك يُقال هنا: لا يضيع بينهما
        foreach (range(1, 6) as $i) $this->invoice('BIG-' . $i, 1, ['total' => 9000 + $i]);
        $this->assertStringContainsString('مستحق متأخر: شركة INV-LATE', $this->get(route('ceo', ['fresh' => 1]))->getContent());
    }

    public function test_تأجيل_السبب_تأجيل_كل_من_يقوله_وإعادته_إعادتهم(): void
    {
        $doc = $this->invoice('INV-7', 5);
        $keys = ['fin.overdue:' . $doc->id, 'expiry:fin:' . $doc->id . ':due'];
        $until = now()->addDays(3)->toDateString();

        $this->post(route('recs.act'), ['skey' => $keys[0], 'do' => 'snooze', 'until' => $until])->assertRedirect();
        $after = ActionCenter::signals(true);
        $this->assertSame([], array_filter($after['visible'], fn ($m) => in_array($m['key'], $keys, true)), 'عاد من بابٍ آخر');
        $this->assertSame([1, $until], [$after['snoozed'], $after['hidden'][0]['snoozed_until']]);
        $this->assertSame(2, SignalState::whereIn('skey', $keys)->where('state', 'snoozed')->count(), 'من بقي بلا تأجيلٍ يعيده يومَ يسكت الآخر');

        $this->post(route('recs.act'), ['skey' => $keys[0], 'do' => 'reopen'])->assertRedirect();
        $this->assertSame(0, SignalState::whereIn('skey', $keys)->count());
        $this->assertSame($keys[0], $this->line('fin:' . $doc->id . ':due')['key']);

        // الإقرارُ «رأيتُها» لا «حُلَّت»: يبقى السطرُ بوسمه
        $this->post(route('recs.act'), ['skey' => $keys[0], 'do' => 'ack'])->assertRedirect();
        $this->assertSame('ack', $this->line('fin:' . $doc->id . ':due')['state']);
    }

    /** ما أُجِّل قبل أن يُجمع السطرُ أُجِّل كلٌّ إلى يومه */
    public function test_يوم_العودة_يوم_يعود_السطر_فعلاً(): void
    {
        $doc = $this->invoice('INV-7', 5);   // «مهم» عند المستحقّات، «حرج» عند رادار المواعيد
        [$light, $grave] = ['fin.overdue:' . $doc->id, 'expiry:fin:' . $doc->id . ':due'];
        foreach ([[3, 6, 6], [6, 3, 3]] as [$lightDays, $graveDays, $back]) {
            SignalState::query()->delete();
            $this->assertTrue(ActionCenter::disposition($light, 'snooze'));
            foreach ([$light => $lightDays, $grave => $graveDays] as $key => $days) {
                SignalState::where('skey', $key)->update(['snoozed_until' => now()->startOfDay()->addDays($days)]);
            }
            $day = now()->startOfDay()->addDays($back);
            $this->assertSame($day->toDateString(), ActionCenter::signals(true)['hidden'][0]['snoozed_until']);

            $this->travelTo($day->copy()->subHour());
            $this->assertNotContains($light, array_column($this->visible(), 'key'));
            $this->travelTo($day->copy()->addHour());
            $this->assertContains($light, array_column($this->visible(), 'key'), 'قيل إنه يعود في هذا اليوم');
            $this->travelBack();
        }
    }

    /** ومن انقضى أجلُه لا يبقى ما قيل يومَه مؤجَّلاً: إن كان يقول ما لم يُقل عند غيره عاد به */
    public function test_من_انقضى_أجله_يعود_بما_يقوله_وحده(): void
    {
        $its = [['key' => 'a', 'sev' => 'مهم', 'type' => 'system', 'causes' => ['y'], 'state' => 'snoozed', 'snoozed_until' => '2026-01-02', 'told' => ['x', 'y']],
            ['key' => 'b', 'sev' => 'حرج', 'type' => 'system', 'causes' => ['x'], 'state' => 'snoozed', 'snoozed_until' => '2026-01-09', 'told' => ['x']]];
        $this->assertSame('2026-01-02', (fn () => self::returnsOn($its))->bindTo(null, ActionCenter::class)());
    }

    public function test_الحرج_لا_يخفى_دائماً_من_باب_من_يقوله_أخف_منه(): void
    {
        $doc = $this->invoice('INV-7', 5);   // «مهم» عند المستحقّات، «حرج» عند رادار المواعيد
        $this->assertFalse($this->line('fin:' . $doc->id . ':due')['can_dismiss']);
        $this->assertFalse(ActionCenter::disposition('fin.overdue:' . $doc->id, 'dismiss'));

        // وما أُخفي قبل أن يصير حرجاً يعود حين يصير
        $soon = $this->invoice('INV-9', -3);
        $this->line('fin:' . $soon->id . ':due');
        $this->assertTrue(ActionCenter::disposition($key = 'expiry:fin:' . $soon->id . ':due', 'dismiss'));
        $this->assertNotContains($key, array_column($this->visible(), 'key'));
        $this->travel(4)->days();
        $this->assertSame('حرج', $this->line('fin:' . $soon->id . ':due')['sev']);
    }

    public function test_تأجيل_ما_نقله_التنبيه_يسكت_التنبيه_معه(): void
    {
        $this->everythingAtOnce();
        $jobs = $this->line('health.scheduler');
        $this->assertTrue(ActionCenter::disposition($jobs['key'], 'snooze'));
        DB::table('alert_instances')->where('dedup_key', 'like', 'alert:health.scheduler:%')->update(['severity' => 'critical']);
        $this->assertNotContains('health.scheduler', array_merge(...array_map(OneCause::causes(...), $this->visible())), 'التنبيهُ ينقل ما أُجِّل، فلا يعيده');
    }

    /** حالُ السبب من حال من يقوله: لا يسكت أشدُّ بتأجيل أخفَّ منه، ولا يعود ما أُجِّل من باب من هو مثلُه أو دونه */
    public function test_حال_السبب_كحال_أشد_من_يقوله(): void
    {
        $says = fn (string $sev, string $state, string $type = 'system') => compact('sev', 'state', 'type');
        $standing = fn (array ...$its) => (fn () => self::standing($its))->bindTo(null, ActionCenter::class)();

        $this->assertSame('open', $standing($says('مهم', 'snoozed'), $says('حرج', 'open', 'alert')), 'تنبيهٌ أشدُّ ممّا أُجِّل يعود');
        $this->assertSame('snoozed', $standing($says('مهم', 'snoozed'), $says('مهم', 'open', 'alert')), 'ومثلُه ينقل عنه');
        $this->assertSame('snoozed', $standing($says('حرج', 'snoozed'), $says('حرج', 'open', 'alert')), 'ولو كان حرجاً');
        $this->assertSame('open', $standing($says('مهم', 'snoozed'), $says('حرج', 'open')), 'ومركزٌ آخر وجده حرجاً');
        $this->assertSame('open', $standing($says('حرج', 'snoozed'), $says('حرج', 'open')), 'الحرجُ المفتوحُ لا يسكته حرجٌ أُجِّل قبله');
        $this->assertSame('dismissed', $standing($says('مهم', 'dismissed'), $says('اطّلاع', 'open')));
        $this->assertSame('snoozed', $standing($says('مهم', 'dismissed'), $says('اطّلاع', 'snoozed')), 'ما يعود يوماً غيرُ ما لا يعود');
        $this->assertSame('ack', $standing($says('حرج', 'ack'), $says('مهم', 'open')));
        $this->assertSame('open', $standing($says('مهم', 'ack'), $says('حرج', 'open')), 'الإقرارُ بالأخفِّ ليس إقراراً بالأشدّ');
        $this->assertSame('ack', $standing($says('مهم', 'ack'), $says('مهم', 'snoozed')));
        $this->assertSame('open', $standing($says('مهم', 'open', 'alert')));
    }

    /** @param array<string, array{0: string, 1?: array<string, mixed>}> $components */
    private function lineOf(string $key, array $components, string $list = 'visible'): ?array
    {
        $health = ['components' => array_map(fn ($c) => ['status' => $c[0], 'label' => 'مكوّن', 'why' => 'سبب', 'data' => $c[1] ?? []], $components)];

        return array_column(ActionCenter::signals(true, null, fn () => $health)[$list], null, 'key')[$key] ?? null;
    }

    /** ما يقوله المكوّنُ الجامعُ اليومَ وما قاله يومَ أُجِّل: ما جدّ يُقال، وما خفّ أو بقي لا يعود */
    public function test_ما_جد_في_المكون_بعد_تأجيله_يقال(): void
    {
        [$down, $weak, $ok] = [Health::UNAVAILABLE, Health::DEGRADED, Health::HEALTHY];
        $jobs = fn (string ...$status) => ['jobs' => array_map(fn ($s) => ['status' => $s], $status)];
        $links = fn (string ...$status) => ['items' => array_map(fn ($s) => ['status' => $s], $status)];
        $cases = [
            'مجدولةٌ أخرى وقفت' => ['scheduler', [$down, $jobs(digest: $down, alerts: $ok)], [$down, $jobs(digest: $down, alerts: $down)], true],
            'مجدولةٌ أخرى تأخّرت' => ['scheduler', [$weak, $jobs(digest: $weak, alerts: $ok)], [$weak, $jobs(digest: $weak, alerts: $weak)], true],
            'المتأخّرةُ وقفت' => ['scheduler', [$weak, $jobs(digest: $weak)], [$down, $jobs(digest: $down)], true],
            'إحدى الواقفتين عادت' => ['scheduler', [$down, $jobs(digest: $down, alerts: $down)], [$down, $jobs(digest: $ok, alerts: $down)], false],
            'تكاملٌ آخر انقطع' => ['integrations', [$down, $links(telegram: $down, mail: $ok)], [$down, $links(telegram: $down, mail: $down)], true],
            'تكاملٌ آخر تعثّر' => ['integrations', [$weak, $links(telegram: $weak, mail: $ok)], [$weak, $links(telegram: $weak, mail: $weak)], true],
            'حادثةٌ بعد إصلاح السلسلة' => ['security', [$down, ['chain_state' => 'bad']], [$weak, ['chain_state' => 'ok', 'incident_ids' => ['7']]], true],
            'حادثةٌ والسلسلةُ مكسورة' => ['security', [$down, ['chain_state' => 'bad']], [$down, ['chain_state' => 'bad', 'incident_ids' => ['7']]], true],
            'حادثةٌ ثانية' => ['security', [$weak, ['incident_ids' => ['7']]], [$weak, ['incident_ids' => ['7', '8']]], true],
            'أُغلقت إحدى الحادثتين' => ['security', [$weak, ['incident_ids' => ['7', '8']]], [$weak, ['incident_ids' => ['8']]], false],
            'مفتاحُ طوارئ' => ['security', [$weak, ['incident_ids' => ['7']]], [$weak, ['incident_ids' => ['7'], 'frozen' => ['exports']]], true],
            'السلسلةُ صارت مكسورةً بعد أن تعذّر فحصُها' => ['security', [$weak, ['chain_state' => 'unknown']], [$down, ['chain_state' => 'bad']], true],
            'خللُ إعدادٍ ثانٍ' => ['config', [$weak, ['issues' => ['APP_URL ليس https']]], [$weak, ['issues' => ['APP_URL ليس https', 'APP_DEBUG مفعّل في الإنتاج']]], true],
            'البطيءُ وقف' => ['db', [$weak], [$down], true],
            'الواقفُ صار بطيئاً' => ['db', [$down], [$weak], false],
            'بقي كما هو' => ['storage', [$weak], [$weak], false],
        ];
        foreach ($cases as $name => [$key, $then, $now, $returns]) {
            foreach (['snooze' => 'snoozed', 'ack' => 'ack'] as $do => $state) {
                SignalState::query()->delete();
                $this->assertNotNull($this->lineOf('health.' . $key, [$key => $then]), $name . ': لم يُقل أوّلاً');
                $this->assertTrue(ActionCenter::disposition('health.' . $key, $do, now()->addDays(7)->toDateString()));
                $this->assertSame($state, $this->lineOf('health.' . $key, [$key => $then], $do === 'ack' ? 'visible' : 'hidden')['state'] ?? null, $name . ': لم يُؤخذ التصرّف');

                $this->assertSame($returns ? 'open' : $state, $this->lineOf('health.' . $key, [$key => $now], $returns || $do === 'ack' ? 'visible' : 'hidden')['state'] ?? null, $name . ' بعد ' . $do);
            }
        }
    }

    /** ومركزُ الصحّة يسمّي الحادثةَ في كلِّ حالٍ للسلسلة: وإلا أخفى كسرٌ أُجِّل ما فُتح بعده */
    public function test_الحادثة_تسمى_والسلسلة_سليمة_أو_مكسورة_أو_تعذر_فحصها(): void
    {
        foreach (['أوّل', 'ثانٍ', 'ثالث'] as $a) hub_audit($a);
        hub_open_incident('دخولٌ غريبٌ إلى حساب', 'حرج', 'security', 'one-cause');
        $id = (string) DB::table('incidents')->orderBy('id')->value('id');
        $this->hubSetting('security.freeze_exports', '1');
        $says = function () {
            $data = Health::check()['components']['security']['data'];

            return [$data['chain_state'], $data['incident_ids'], $data['frozen']];
        };
        $this->assertSame(['ok', [$id], ['exports']], $says());

        DB::table('audits')->where('action', 'ثانٍ')->update(['action' => 'عُبث به']);
        $this->assertSame(['bad', [$id], ['exports']], $says());

        DB::listen(fn ($q) => str_contains($q->sql, 'audits') ? throw new \RuntimeException('تعذّرت قراءةُ التدقيق (اختبار)') : null);
        $this->assertSame(['unknown', [$id], ['exports']], $says());
    }

    /** ما يقوله الأخفُّ معه ليس جديداً: التنبيهُ عن المجدولة نفسِها، وعددُ ما أُجِّل */
    public function test_من_ينقل_ما_أجل_لا_يعيده_ومن_ينقل_غيره_يعيده(): void
    {
        $down = fn (string ...$jobs) => ['scheduler' => [Health::DEGRADED, ['jobs' => array_fill_keys($jobs, ['status' => Health::UNAVAILABLE])]]];
        $alert = fn (string $key, ?string $subject, array $more = []) => DB::table('alert_instances')->insert($more + ['rule_id' => (string) Str::uuid(), 'subject' => $subject, 'dedup_key' => $key, 'title' => $key,
            'severity' => 'medium', 'status' => 'triggered', 'count' => 1, 'first_at' => now(), 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->lineOf('health.scheduler', $down('digest'));
        $this->assertTrue(ActionCenter::disposition('health.scheduler', 'snooze', now()->addDays(7)->toDateString()));

        $alert('alert:health.scheduler:r1:digest', 'digest', ['incident_id' => $open = (string) Str::uuid()]);
        $hidden = $this->lineOf('health.scheduler', $down('digest'), 'hidden');
        $this->assertSame(['alert:health.scheduler:r1:digest'], $this->tellers($hidden ?? ['also' => []]), 'التنبيهُ عمّا أُجِّل، ولو فُتحت له حادثة');

        // وحادثتُه نفسُها يقولها مركزُ الأمن: سطرُها عنه لا عمّا أُجِّل
        $line = $this->lineOf('health.scheduler', $down('digest') + ['security' => [Health::DEGRADED, ['incident_ids' => [$open]]]]);
        $this->assertSame('open', $line['state'] ?? null, 'حادثةٌ أمنيةٌ فُتحت بعد التأجيل');

        // وتنبيهُ العدد: يعدّ عطلاً أُجِّل، ولكلٍّ ممّا يعدّه سطرُه
        SignalState::query()->delete();
        DB::table('alert_instances')->delete();
        DB::table('error_events')->insert(['id' => (string) Str::uuid(), 'hash' => str_repeat('a', 64), 'kind' => 'php', 'message' => 'انهيار', 'file' => 'a.php', 'line' => 1,
            'severity' => 'CRITICAL', 'status' => 'جديد', 'count' => 9, 'first_seen' => now(), 'last_seen' => now()]);
        $this->visible();
        $this->assertTrue(ActionCenter::disposition($error = 'error.critical:' . str_repeat('a', 64), 'snooze', now()->addDays(7)->toDateString()));
        $alert('alert:errors.critical_count:r1', null);
        $this->assertSame([], array_filter($this->visible(), fn ($m) => $m['key'] === $error), 'عددُ الأعطال أعاد عطلاً أُجِّل');
    }

    /** تصرّفٌ كُتب قبل أن يُحفظ ما قيل: يبقى كما كان، والعمودُ الغائبُ لا يُسقط التصرّف */
    public function test_تصرف_اقدم_من_العمود_يبقى(): void
    {
        $slow = ['db' => [Health::DEGRADED]];
        $this->lineOf('health.db', $slow);
        $this->assertTrue(ActionCenter::disposition('health.db', 'snooze', now()->addDays(7)->toDateString()));
        $this->assertSame(['health.db'], SignalState::where('skey', 'health.db')->sole()->said);
        SignalState::query()->update(['said' => null]);
        $this->assertNotNull($this->lineOf('health.db', ['db' => [Health::UNAVAILABLE]], 'hidden'));

        Schema::table('signal_states', fn ($t) => $t->dropColumn('said'));
        $this->assertTrue(ActionCenter::disposition('health.db', 'ack'));
        $this->assertSame('ack', $this->lineOf('health.db', $slow)['state'] ?? null);
    }

    /** ما يقوله التنبيهان عن شركتين أمران، وقاعدتان على الشيء نفسِه أمرٌ واحد */
    public function test_شركتان_أمران(): void
    {
        $row = fn (string $key, string $title) => ['key' => $key, 'title' => $title, 'sev' => 'مهم', 'type' => 'alert', 'url' => '/', 'why' => ''];
        $its = OneCause::together([$row('alert:sales.decline:co-1', 'أ'), $row('alert:sales.decline:co-2', 'ب'),
            $row('alert:security.denials:r1:1.1.1.1', 'ج') + ['causes' => ['security.denials:1.1.1.1']], $row('alert:security.denials:r2:1.1.1.1', 'د') + ['causes' => ['security.denials:1.1.1.1']],
            $row('alert:security.denials:r1:2.2.2.2', 'هـ') + ['causes' => ['security.denials:2.2.2.2']]]);
        $this->assertSame(['أ', 'ب', 'ج', 'هـ'], array_column($its, 'title'));
        $this->assertSame([0, 0, 1, 0], array_map(fn ($m) => count($m['also']), $its));

        // وتنبيهُ العدد تحت أشدِّ ما يعدّه لا تحت أوّله
        $its = OneCause::together([$row('error.critical:x', 'أخفّ'), ['sev' => 'حرج'] + $row('error.critical:y', 'أشدّ'),
            $row('alert:errors.critical_count:r1', 'عددُها') + ['causes' => ['errors.critical_count'], 'counts' => 'error.critical:']]);
        $this->assertSame(['أخفّ' => [], 'أشدّ' => ['عددُها']], array_combine(array_column($its, 'title'), array_map(fn ($m) => array_column($m['also'], 'title'), $its)));
    }

    /** ما قالته الصفحةُ في موضعٍ آخر يسقط من هنا، ولو كان ما قالته يخصّ من يأتي تابعاً في السطر */
    public function test_ما_قيل_عن_تابع_في_السطر_قيل(): void
    {
        $row = fn (string $key, string ...$causes) => ['key' => $key, 'title' => $key, 'sev' => 'حرج', 'type' => 'system', 'causes' => $causes];
        $its = OneCause::together([$row('a', 'x'), $row('b', 'x', 'y'), $row('c', 'z')]);
        $this->assertSame(['a', 'c'], array_column($its, 'key'));
        $this->assertSame(['c'], array_column(OneCause::besides($its, ['y']), 'key'));
        $this->assertSame(['a', 'c'], array_column(OneCause::besides($its, ['w']), 'key'));
    }

    /** ما نبّه إليه تنبيهٌ يبقى في مركز التحكّم، ولو تصدّر سطرَه من ليس من النظام */
    public function test_سطر_يشترك_فيه_النظام_وغيره_يبقى_في_مركز_التحكم(): void
    {
        $bill = ['key' => 'fin.overdue:1', 'title' => 'فاتورة', 'sev' => 'مهم', 'type' => 'money'];
        $alert = ['key' => 'alert:fin.total:r1', 'title' => 'تنبيه', 'sev' => 'مهم', 'type' => 'alert', 'causes' => ['fin:1:due']];
        $this->assertSame(['fin.overdue:1'], array_column(AttentionQueue::forControl(OneCause::together([$bill, $alert])), 'key'));
        $this->assertSame([], AttentionQueue::forControl(OneCause::together([$bill])));
    }

    /** لا يُذكر لقارئٍ من قال ما لا يراه: يُجمع ما وصله هو */
    public function test_المراقب_بلا_مالية_لا_يقرأ_الفاتورة_في_سطر_غيرها(): void
    {
        $doc = $this->invoice('INV-LATE', 90);
        $role = Role::create(['name' => 'مراقب', 'scope' => 'all', 'flags' => ['monitor' => 1], 'matrix' => []]);
        $this->employee->update(['role_id' => $role->id]);
        $this->actingAs($this->employee->fresh());
        $page = $this->get(route('recs', ['fresh' => 1]))->assertOk()->getContent();
        $this->assertStringNotContainsString('INV-LATE', $page);
        $this->assertFalse(ActionCenter::disposition('fin.overdue:' . $doc->id, 'snooze'), 'ولا يتصرّف فيما لا يراه');
    }
}
