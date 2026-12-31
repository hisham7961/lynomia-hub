<?php

namespace Tests\Feature\Review33;

use App\Models\AiBudget;
use App\Models\AiMandate;
use App\Models\AiRun;
use App\Models\AiUsageEvent;
use App\Models\AiVoice;
use App\Models\AlertRule;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Decision;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\KbArticle;
use App\Models\Meeting;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiLedger;
use App\Support\Ai\Workforce\Costs;
use App\Support\Ai\Workforce\Heard;
use App\Support\Ai\Workforce\Mandates;
use App\Support\Ai\Workforce\OfficeKnowledge;
use App\Support\Ai\Workforce\Offices;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\SkillBook;
use App\Support\Ai\Workforce\Voices;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

/** ما طُلب إثباتُه في المراجعة الثانية: الاستعادةُ، وما قبل الهجرة، وحافّةُ الشهر، وعاصفةُ التنبيهات، وبوّابةُ العميل */
class ProofTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private const SEES = ['decisions' => ['v' => 1, 'a' => 1, 'e' => 1], 'meetings' => ['v' => 1, 'a' => 1, 'e' => 1], 'projects' => ['v' => 1]];

    private const NEW = ['ai_offices', 'ai_plans', 'ai_plan_steps', 'ai_skill_stops', 'ai_knowledge', 'ai_reviews', 'ai_trials', 'ai_voices', 'ai_mandates'];

    /** أعمدةٌ أضافتها الدفعةُ إلى جداولَ قائمة */
    private const ADDED = ['ai_offices' => ['needs_review'], 'ai_runs' => ['flow_id', 'heard_until', 'mandate_id', 'fault'], 'ai_voices' => ['question'], 'ai_usage_events' => ['office_id', 'deployment_id', 'order_id', 'run_id']];

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file) @unlink($this->file);
        self::forgetColumns();
        parent::tearDown();
    }

    private static function forgetColumns(): void
    {
        (new \ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    /** صفوفُ الجداول الجديدة كما هي، عموداً عموداً @return array<string, list<array<string, mixed>>> */
    private function kept(): array
    {
        $out = [];
        foreach (self::NEW as $t) {
            $out[$t] = array_values(DB::table($t)->orderBy('id')->get()->map(function (object $r) {
                $a = (array) $r;
                ksort($a);

                return $a;
            })->all());
        }

        return $out;
    }

    public function test_الجداولُ_الجديدة_تعود_من_النسخة_عموداً_عموداً_وتعمل(): void
    {
        $co = (string) $this->alpha->id;
        $o = Offices::open($this->boss, ['company' => $co, 'name' => 'المخزون', 'responsible' => (string) $this->lead->id])['office'];
        $d = $this->hired(['office' => $o->id]);
        $r = $this->reviewed($d);
        $p = Plans::propose($this->lead, $co, 'ماذا سينفد من المخزون؟')['plan'];
        $gave = Plans::give($this->lead, $p, Plans::show($this->lead, $p)['seal']);
        $this->assertTrue($gave['ok'], (string) ($gave['why'] ?? ''));
        $this->assertTrue(SkillBook::stop($this->boss, $co, 'hub_sales_change', 'أرقام المبيعات تُراجع')['ok']);
        $a = KbArticle::query()->forceCreate(['title' => 'سياسة المخزون', 'body' => 'نطلب من جديد حين يبقى ما يكفي أسبوعين.', 'cat' => 'سياسة', 'company_id' => $co, 'status' => 'منشور', 'archived' => false, 'created_by' => $this->owner->id]);
        $k = OfficeKnowledge::approve($this->owner->fresh(), $co, null, (string) $a->id, OfficeKnowledge::digest($a), '2027-06-30');
        $this->assertTrue($k['ok'], (string) ($k['why'] ?? ''));
        $at = ['created_at' => now(), 'updated_at' => now(), 'company_id' => $co, 'deployment_id' => $d->id];
        DB::table('ai_reviews')->insert($at + ['id' => (string) Str::uuid(), 'run_id' => $r->id, 'verdict' => 'faults', 'fault' => 'number', 'note' => 'الرقم قديم', 'reviewer_id' => $this->owner->id, 'reviewed_at' => now()]);
        DB::table('ai_trials')->insert($at + ['id' => (string) Str::uuid(), 'version_id' => $d->version_id, 'total' => 9, 'passed' => 8, 'failed' => '["leak"]', 'set_digest' => str_repeat('a', 64), 'ran_by' => $this->boss->id, 'ran_at' => now()]);
        DB::table('ai_voices')->insert($at + ['id' => (string) Str::uuid(), 'module' => 'decisions', 'record_id' => (string) Str::uuid(), 'session_id' => (string) Str::uuid(), 'round' => 2, 'task_id' => $r->task_id, 'asked_by' => $this->lead->id, 'question' => 'أنفتح الفرع؟']);
        DB::table('ai_mandates')->insert($at + ['id' => (string) Str::uuid(), 'version_id' => $d->version_id, 'goal' => 'راقب المخزون', 'rounds' => 3, 'ends_on' => '2027-01-30', 'written_by' => $this->owner->id, 'written_at' => now()]);
        // وما أُضيف إلى جداولَ قائمة: لكلِّ عمودٍ قيمةٌ ليست فراغَه
        $some = (string) Str::uuid();
        DB::table('ai_offices')->update(['needs_review' => true]);
        DB::table('ai_runs')->update(['flow_id' => $some, 'heard_until' => 77, 'mandate_id' => $some, 'fault' => 'number']);
        AiLedger::open(['company_id' => $co, 'purpose' => 'workforce', 'estimate_micro' => 5, 'reserved_micro' => 5]);
        DB::table('ai_usage_events')->update(['office_id' => $o->id, 'deployment_id' => $d->id, 'order_id' => $r->task_id, 'run_id' => $r->id]);
        $added = fn () => array_map(fn (string $t) => DB::table($t)->orderBy('id')->get(['id', ...self::ADDED[$t]])->map(fn (object $x) => array_map(strval(...), (array) $x))->all(), array_combine(array_keys(self::ADDED), array_keys(self::ADDED)));
        $columns = $added();
        foreach ($columns as $t => $x) {
            $this->assertNotSame([], $x, $t);
            foreach ($x as $row) $this->assertNotContains('', $row, $t);
        }
        $was = $this->kept();
        foreach ($was as $t => $x) $this->assertNotSame([], $x, "لا صفَّ في {$t}، فلا يُثبت شيء");

        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($x, $y) => filemtime($y) <=> filemtime($x));
        $this->file = $files[0];
        foreach ([...self::NEW, 'ai_usage_events', 'ai_runs'] as $t) DB::table($t)->delete();
        $this->artisan('hub:import', ['file' => $this->file])->assertExitCode(0);
        Cache::flush();

        foreach ($this->kept() as $t => $x) $this->assertEquals($was[$t], $x, $t);
        $this->assertEquals($columns, $added());
        $this->assertArrayHasKey('hub_sales_change', array_flip(SkillBook::stopped($co)));
        $this->assertSame('on', OfficeKnowledge::of($this->owner->fresh(), $co)[0]['state']);
        $this->assertSame([(string) $o->id], Offices::visible($this->lead->fresh())->pluck('id')->map(strval(...))->all());
    }

    /** الشيفرةُ تصل قبل `migrate`: ما كان يعمل يبقى، وما لا جدولَ له لا يسقط به شيء */
    public function test_قبل_الهجرة_تعمل_الشاشاتُ_والدورةُ_والنسخة(): void
    {
        $files = array_reverse(glob(database_path('migrations/2027_01_12_0001*.php')) ?: []);
        $this->assertCount(13, $files);
        foreach ($files as $f) (require $f)->down();
        SchemaCache::flush();
        Cache::flush();
        self::forgetColumns();
        $this->assertSame([], array_values(array_filter(self::NEW, Schema::hasTable(...))));

        $this->setRole($this->lead, ['matrix' => self::RIGHTS + self::SEES]);
        $d = $this->hired(['level' => 3, 'cadence' => 'weekly']);
        $t = $this->given($d);
        Runner::tick();
        $this->assertSame('review', $this->run1($t)->state, (string) $this->run1($t)->why);
        $co = (string) $this->alpha->id;
        $dec = Decision::create(['title' => 'فتح فرع', 'date' => '2026-12-30', 'status' => 'لم يبدأ', 'company_id' => $co]);
        $m = Meeting::create(['title' => 'اجتماع', 'dt' => '2027-01-02 10:00', 'status' => 'مجدول', 'company_id' => $co]);
        // جوابُ كلٍّ بعينه: شاشةُ ما قبلها كما كانت، وما لا جدولَ له «غير موجود» لا خطأ
        $said = [];
        $web = ['/ai/workforce', '/ai/workforce/skills', '/ai/workforce/knowledge', '/ai/workforce/' . $d->id, '/m/tasks/' . $t->id];
        $ops = '/api/mobile/v1/ops/workforce';
        $phone = [$ops, $ops . '/day', $ops . '/learning', $ops . '/' . $d->id, $ops . '/tasks/' . $t->id, $ops . '/voices/decisions/' . $dec->id, $ops . '/plans/' . Str::uuid()];
        foreach (['owner' => $this->owner, 'lead' => $this->lead, 'boss' => $this->boss] as $who => $u) {
            $this->actingAs($u->fresh())->identityConfirmed();
            foreach ($web as $url) $said[$who][] = $this->get($url)->status();
            $auth = $this->bearer((string) $this->mobileLogin($u->fresh())['access_token']);
            foreach ($phone as $url) $said[$who][] = $this->withHeaders($auth)->getJson($url)->status();
            $this->flushHeaders();
        }
        $right = [...array_fill(0, 11, 200), 404];
        // والمديرُ لا يرى القرارات، فآراءُ الموظفين فيها غيرُ موجودةٍ له
        $this->assertSame(['owner' => $right, 'lead' => $right, 'boss' => array_replace($right, [10 => 404])], $said);
        $this->actingAs($this->lead->fresh());
        foreach (['/m/decisions/' . $dec->id, '/m/meetings/' . $m->id] as $url) $this->get($url)->assertOk();
        $this->actingAs($this->owner->fresh())->get(route('ai.budgets.index'))->assertOk();
        $this->get('/admin/flows?m=clients')->assertOk();
        $this->assertFalse(Plans::propose($this->lead->fresh(), $co, 'ماذا سينفد؟')['ok']);
        $this->assertSame(0, Heard::goOver());
        (new AlertEngine)->daily();
        $this->artisan('hub:backup')->assertExitCode(0);
        $all = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($all, fn ($x, $y) => filemtime($y) <=> filemtime($x));
        $this->file = $all[0];
    }

    /** الشهرُ شهرُ المنشأة: ما وقع قبل منتصف ليلها للشهر السابق، وما بعده للجديد ولو كان في غرينتش ما زال أمس */
    public function test_حافّةُ_الشهر_بتوقيت_المنشأة_للكلفة_والسقف(): void
    {
        $tz = BusinessDate::tz();
        $d = $this->hired(['level' => 1]);
        $b = AiBudget::create(['key' => 'm', 'label' => 'الشهر', 'scope_type' => 'company', 'scope_id' => (string) $this->alpha->id, 'period' => 'monthly', 'limit_micro' => 90_000_000, 'enforce' => true, 'enabled' => true]);
        $spent = [];
        foreach (['2026-12-31 23:59:40' => '2026-12', '2027-01-01 00:00:20' => '2027-01'] as $when => $month) {
            $this->travelTo(CarbonImmutable::parse($when, $tz));
            if ($month === '2027-01') {
                $this->assertSame('2026-12-31', now()->utc()->toDateString());
                $this->assertSame(0, Costs::month($this->owner->fresh())['total']['calls'], 'بدأ الشهرُ ولم يُنفق فيه شيء');
            }
            $this->given($d, 'ماذا سينفد؟ ' . $month);
            Runner::tick();
            $mine = AiUsageEvent::query()->count() - array_sum(array_column($spent, 0));
            $this->assertGreaterThan(0, $mine);
            $this->assertSame([$mine, $month], [Costs::month($this->owner->fresh())['total']['calls'], AiBudgets::periodKey('monthly')]);
            $row = DB::table('ai_budget_periods')->where('budget_id', $b->id)->where('period_key', $month)->first();
            $this->assertNotNull($row, "لا صفَّ لشهر {$month}");
            $this->assertSame($mine, (int) $row->requests, $month);
            $spent[$month] = [$mine, (int) $row->spent_micro];
        }
        foreach ($spent as $month => [, $micro]) {
            $this->assertGreaterThan(0, $micro, $month);
            $this->assertSame($micro, (int) DB::table('ai_budget_periods')->where('budget_id', $b->id)->where('period_key', $month)->value('spent_micro'));
        }
    }

    /** ٤٠٠ تنبيهٍ في دقيقة: عملٌ واحدٌ ونداءٌ واحد، والنظرُ فيها لا يكبر بعددها */
    public function test_عاصفةُ_تنبيهاتٍ_عملٌ_واحدٌ_ونداءٌ_واحد(): void
    {
        $this->lead = $this->person('مسؤول يرى العملاء', [$this->alpha->id]);
        $d = $this->hired(['level' => 3, 'cadence' => 'weekly', 'responsible' => (string) $this->lead->id]);
        AiRun::create(['task_id' => 'x', 'deployment_id' => $d->id, 'company_id' => $d->company_id, 'number' => 1, 'came_from' => 'self', 'state' => 'accepted',
            'period_key' => 'weekly:' . BusinessDate::now()->startOfWeek(\Carbon\CarbonInterface::SUNDAY)->toDateString()]);
        Flow::create(['name' => 'تنبيه', 'module' => 'clients', 'event' => 'alert', 'enabled' => true, 'created_by' => (string) $this->owner->id, 'actions' => [['type' => 'digital', 'deployment' => $d->id, 'text' => 'ما الذي سينفد قريباً؟']]]);
        // القاعدةُ لا تُطلق فوق خمسين في الدورة: فالعاصفةُ ثماني قواعد معاً
        foreach (range(0, 7) as $i) AlertRule::create(['name' => 'عميل ينتظر ' . $i, 'mod' => 'clients', 'field' => 'name', 'op' => 'يحتوي', 'val' => "ناقص {$i} ", 'status' => 'مفعّلة', 'to_id' => (string) $this->lead->id, 'every' => 7]);
        $storm = function (int $n, string $tag): array {
            foreach (array_chunk(range(1, $n), 200) as $some) {
                DB::table('clients')->insert(array_map(fn (int $i) => ['id' => (string) Str::uuid(), 'name' => 'ناقص ' . $i % 8 . " {$tag} {$i}", 'company_id' => (string) $this->alpha->id, 'created_at' => now(), 'updated_at' => now()], $some));
            }
            (new AlertEngine)->daily();
            $this->travel(6)->minutes();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $made = Heard::goOver();
            $q = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$made, $q];
        };
        [$one, $few] = $storm(5, 'أ');
        $this->assertSame(1, $one);
        Runner::tick();
        AiRun::query()->where('came_from', 'rule')->update(['state' => 'accepted']);

        [$two, $many] = $storm(400, 'ب');
        $this->assertGreaterThan(350, FlowRun::query()->where('event', 'alert')->count(), 'لم تقع عاصفة');
        $this->assertSame(1, $two);
        $this->assertSame(0, Heard::goOver());
        $this->assertLessThanOrEqual($few + 5, $many, "استعلاماتُ النظر كبرت بعدد التنبيهات: {$few} ثم {$many}");
        Runner::tick();
        Runner::tick();
        $this->assertSame([2, 2], [AiRun::query()->where('came_from', 'rule')->count(), count($this->sent)]);
    }

    /** ما أُقرّ من ورقةٍ يحمل عميلَ الاجتماع: لا يبلغ حسابَ ذلك العميل من أيِّ بابٍ مفتوحٍ له */
    public function test_قرارٌ_أُقرّ_من_ورقةٍ_لا_يبلغ_بوّابةَ_عميله(): void
    {
        $this->setRole($this->lead, ['matrix' => self::RIGHTS + self::SEES]);
        $this->replies = [['act' => 'draft', 'text' => "المقترحات:\n- نرفع سعر زبرجد على هذا العميل.", 'followup' => null]];
        $c = Client::create(['name' => 'عميل البوابة', 'company_id' => (string) $this->alpha->id, 'stage' => 'عميل حالي']);
        $p = Project::create(['name' => 'مشروع البوابة', 'company_id' => $this->alpha->id, 'client_id' => $c->id, 'status' => 'نشط']);
        $m = Meeting::create(['title' => 'اجتماع البوابة', 'dt' => '2027-01-02 10:00', 'status' => 'مجدول', 'company_id' => $this->alpha->id, 'client_id' => $c->id, 'project_id' => $p->id]);
        $d = $this->hired(['skills' => ['hub_stock_cover', 'hub_meeting']]);
        $this->assertTrue(Voices::ask($this->lead->fresh(), 'meetings', $m, ['employees' => [$d->id], 'cap' => '1', 'project' => (string) $p->id])['ok']);
        Runner::tick();
        $line = Voices::of($this->lead->fresh(), 'meetings', $m)[0]['lines'];
        $this->assertCount(1, $line);
        $ok = Voices::adopt($this->lead->fresh(), AiVoice::query()->sole(), $line[0]['key']);
        $this->assertTrue($ok['ok'], (string) ($ok['why'] ?? ''));
        $made = Decision::query()->sole();
        $this->assertSame((string) $c->id, (string) $made->client_id);

        $role = Role::create(['name' => 'عميل', 'scope' => 'all', 'flags' => [], 'matrix' => self::SEES]);   // ولو أُعطي دورُه الوحدةَ خطأً
        $u = User::create(['name' => 'حساب العميل', 'email' => 'c@portal.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
        ClientMembership::create(['client_id' => $c->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        $this->actingAs($u->fresh());
        $opened = 0;
        foreach (Route::getRoutes() as $r) {
            $n = (string) $r->getName();
            if (! in_array('GET', $r->methods(), true) || ! preg_match('/^(portal\.(?!employee)|m\.(index|show)$|decisions\.|search|notifications\.)/', $n)) continue;
            $url = '/' . preg_replace_callback('/\{([^}?]+)\??\}/', fn ($x) => match (true) {
                $x[1] === 'module' => 'decisions', $n === 'portal.project' => (string) $p->id, default => (string) $made->id }, $r->uri());
            $x = $this->get($url . '?q=' . urlencode('زبرجد'));
            $this->assertLessThan(500, $x->status(), $n);
            $opened += (int) $x->isOk();
            // ما كتبه في البحث يعود في خانته: يُبحث عن بقيّة العنوان
            $this->assertStringNotContainsString('نرفع سعر', (string) $x->getContent(), $n);
        }
        $this->assertGreaterThan(5, $opened, 'لم تُفتح بوّابتُه، فلا يُثبت شيء');
        $this->get('/m/decisions/' . $made->id)->assertRedirect();   // يُعاد إلى بوّابته
    }
}
