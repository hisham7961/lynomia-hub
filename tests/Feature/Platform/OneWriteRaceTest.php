<?php

namespace Tests\Feature\Platform;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\MobileSession;
use App\Models\MobileStepupGrant;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\OneWrite;
use App\Support\Collaboration\AttachmentService;
use App\Support\Mobile\MobileSessionService;
use App\Support\Security\StepUp;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * طلبُ من تحدّه شركاتُه معاملةٌ واحدة (`OneWrite`)، وغيرُه يكتب في أثنائها. باتّصالين حقيقيّين على كلِّ نموذجٍ مرقَّم: من سُبق إلى
 * رقمه يأخذ التالي، ومن سُبق إلى نطاقه يُقال له من سبقه، ومن أُلغيت معاملتُه لتعاطلٍ تُعاد له أو يُقال له.
 */
class OneWriteRaceTest extends TestCase
{
    /** بلا غلافِ الاختبار: هو معاملةٌ تُخفي ما نقيس. والقاعدةُ تُبنى من جديد لمن بعدنا */
    protected $connectionsToTransact = [];

    private const NUMBERED = ['contracts' => 'doc_no', 'fin' => 'doc_no', 'changeorders' => 'doc_no', 'assets' => 'code', 'stations' => 'code', 'products' => 'code'];

    private Company $a;

    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('اتصالان على قاعدةٍ واحدة: MySQL وحدَه');
        config(['database.connections.rival' => config('database.connections.' . config('database.default'))]);
        $this->seedCore();
        $this->a = Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $this->b = Company::create(['name_ar' => 'شركة الصفصاف', 'status' => 'نشطة']);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    private function person(): User
    {
        $role = Role::create(['name' => 'دور', 'scope' => 'all', 'flags' => ['combine' => 1, 'fin' => 1], 'matrix' => array_fill_keys([...array_keys(self::NUMBERED), 'quotes', 'websites', 'projects', 'stock', 'tasks'], ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1])]);

        return User::create(['name' => 'شخص', 'email' => 'p@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->a->id], 'company_reach' => 'listed']);
    }

    /** صفٌّ يكتبه غيرُه من اتّصالٍ آخر، يُودَع في لحظته @param array<string, mixed> $with */
    private function rival(string $table, array $with): void
    {
        $row = ['id' => (string) Str::uuid()];
        foreach (Schema::getColumns($table) as $c) {
            if ($c['name'] === 'id' || $c['nullable'] || $c['default'] !== null || $c['auto_increment']) continue;
            $type = strtolower($c['type_name']);
            $row[$c['name']] = match (true) {
                str_contains($type, 'date') || str_contains($type, 'time') => now()->toDateTimeString(),
                (bool) preg_match('/int|dec|num|double|float|real|bool/', $type) => 1,
                str_contains($type, 'json') => '[]',
                default => mb_substr('س' . Str::random(8), 0, 8),
            };
        }
        DB::connection('rival')->table($table)->insert($with + $row);
    }

    /** @param array<string, mixed> $with */
    private function form(string $module, array $with): array
    {
        $out = [];
        foreach (hub_mod($module)['fields'] as $f) {
            if (empty($f['required'])) continue;
            $out[$f['key']] = match ($f['type'] ?? '') {
                'sel' => array_values((array) ($f['options'] ?? []))[0] ?? 'نص',
                'date' => now()->toDateString(), 'dt' => now()->toDateTimeString(), 'num', 'big' => 1, default => 'اسمُه',
            };
        }

        return $with + $out;
    }

    public function test_who_is_overtaken_to_his_number_takes_the_next_on_every_numbered_record(): void
    {
        $this->actingAs($this->person());
        $project = Project::create(['name' => 'مشروع', 'company_id' => $this->a->id]);
        $client = Client::create(['name' => 'عميل', 'company_id' => $this->a->id]);
        foreach (self::NUMBERED as $module => $col) {
            $def = hub_mod($module);
            $class = 'App\\Models\\' . $def['model'];
            $taken = null;
            // قراءةٌ تثبّت الصورةَ حيث تثبت، ثم يسبقه غيرُه إلى رقمه بين ترقيمه وكتابته
            $class::creating(function (Model $m) use (&$taken, $def, $col) {
                if ($taken !== null) return;
                $m->{$col} = $taken = (string) ($m->{$col} ?: $m::{$col === 'code' ? 'nextCode' : 'nextDocNo'}());
                $this->rival($def['table'], [$col => $taken, 'company_id' => $this->a->id]);
            });
            $before = DB::table($def['table'])->count();
            $r = $this->post(route('m.store', $module), $this->form($module, ['companyId' => $this->a->id, 'projectId' => $project->id, 'clientId' => $client->id]));
            $why = "{$module}: {$r->getStatusCode()} " . mb_substr((string) $r->exception?->getMessage(), 0, 300) . json_encode(session('errors')?->all(), JSON_UNESCAPED_UNICODE) . session('err');
            $this->assertNotNull($taken, $why);
            $this->assertSame($before + 2, DB::table($def['table'])->count(), 'ضاع سجلُّه · ' . $why);
            $this->assertSame(1, DB::table($def['table'])->where($col, $taken)->count(), $why);
        }
    }

    /**
     * عمليّاتٌ تحفظ في اللحظة نفسِها، كلٌّ باسم صاحبها. ولا يُقبل فشلُ واحدةٍ منها
     *
     * @param  list<string>  $people
     * @param  array<string, array<string, mixed>>  $models
     */
    private function workers(array $people, int $rounds, array $models): void
    {
        $at = (string) (microtime(true) + 6);
        $env = array_filter(getenv(), 'is_string');
        $procs = [];
        foreach ($people as $who) {
            $p = proc_open([PHP_BINARY, base_path('tests/Support/one_write_worker.php'), $at, $who, (string) $rounds, (string) json_encode($models)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $procs[] = [$p, $pipes];
        }
        foreach ($procs as [$p, $pipes]) {
            $said = stream_get_contents($pipes[1]);
            $this->assertSame('[]', $said, mb_substr($said . stream_get_contents($pipes[2]), 0, 1500));
            $this->assertSame(0, proc_close($p));
        }
    }

    /** وثلاثُ عمليّاتٍ لمن تحدّهم شركاتُهم تحفظ معاً: لا يضيع سجلٌّ ولا يتكرّر رقم، وإن تعاطلت على الفهرس نفسِه */
    public function test_three_limited_people_at_once_lose_nothing(): void
    {
        $u = $this->person();
        $project = Project::create(['name' => 'مشروع', 'company_id' => $this->a->id]);
        $of = ['company_id' => $this->a->id];
        $models = ['App\\Models\\Contract' => $of + ['title' => 'عقد', 'type' => 'خدمات', 'status' => 'مسودة'], 'App\\Models\\ChangeOrder' => $of + ['title' => 'أمر', 'project_id' => $project->id, 'status' => 'مسودة'],
            'App\\Models\\Asset' => $of + ['name' => 'أصل'], 'App\\Models\\Station' => $of, 'App\\Models\\Product' => $of + ['name' => 'منتج']];
        $before = array_map(fn (string $class) => $class::count(), array_combine(array_keys($models), array_keys($models)));
        $this->workers([$u->id, $u->id, $u->id], 4, $models);
        foreach ($models as $class => $with) {
            $col = in_array(class_basename($class), ['Asset', 'Station', 'Product'], true) ? 'code' : 'doc_no';
            $this->assertSame($before[$class] + 12, $class::count(), $class);
            $this->assertSame($class::count(), $class::distinct()->count($col), $class);
        }
    }

    /** ورقمُ العرض بلا فهرسٍ فريد فلا تصادمَ يُلتقط: يكفيه أن يرى ما أُودع قبل أن يُرقَّم */
    public function test_a_quote_is_numbered_after_what_was_saved_during_its_request(): void
    {
        $was = null;
        Quote::saving(function (Quote $q) use (&$was) {
            if ($was !== null) return;
            Quote::nextDocNo();      // قراءةٌ أولى تثبّت الصورةَ حيث تثبت
            $this->rival('quotes', ['doc_no' => $was = Quote::nextDocNo(), 'company_id' => $this->a->id]);
        });
        $client = Client::create(['name' => 'عميل', 'company_id' => $this->a->id]);
        $this->actingAs($this->person())->post(route('m.store', 'quotes'), $this->form('quotes', ['title' => 'عرضي', 'companyId' => $this->a->id, 'clientId' => $client->id, 'docNo' => '']))->assertSessionHasNoErrors();
        $this->assertNotNull($was);
        $this->assertCount(2, Quote::pluck('doc_no')->unique());
    }

    /** واثنان يُرقَّمان في اللحظة نفسِها، للمالك ولمن تحدّه شركاتُه: لا يأخذان رقماً واحداً */
    public function test_quotes_numbered_at_once_never_share_a_number(): void
    {
        $quote = ['App\\Models\\Quote' => ['company_id' => $this->a->id, 'title' => 'عرض', 'total' => 0]];
        $this->workers([$this->owner->id, $this->owner->id, $this->person()->id], 15, $quote);
        $this->assertSame([45, 45], [Quote::count(), Quote::distinct()->count('doc_no')]);
    }

    /** ومعاملةٌ أوسعُ ثبتت صورتُها قبل أن يُودع غيرُه تأخذ ما بعد رقمه، وقاعدةٌ لم تُهاجَر تُرقّم كما كانت */
    public function test_a_quote_inside_an_older_transaction_takes_the_next_number(): void
    {
        $quote = ['company_id' => $this->a->id, 'title' => 'عرض', 'total' => 0];
        $this->actingAs($this->owner);
        DB::transaction(function () use ($quote) {
            Quote::count();
            $this->workers([$this->owner->id], 1, ['App\\Models\\Quote' => $quote]);
            Quote::create($quote);
        });
        $this->assertCount(2, Quote::pluck('doc_no')->unique());
        Schema::drop('quote_numbers');
        Quote::create($quote);
        $this->assertCount(3, Quote::pluck('doc_no')->unique());
    }

    /** نطاقٌ سبقه إليه زميل: يُقرأ اسمُ السابق وهو كُتب في أثناء الطلب */
    public function test_who_is_overtaken_to_a_site_is_told_who_was_first(): void
    {
        $done = false;
        \App\Models\Website::saving(function (Model $m) use (&$done) {
            if ($done) return;
            $done = true;
            $this->rival('websites', ['name' => 'موقعُ السابق', 'company_id' => $this->a->id, 'url' => 'https://race.example.test', 'host_key' => $m->host_key ?: 'race.example.test']);
        });
        $r = $this->actingAs($this->person())->post(route('m.store', 'websites'), $this->form('websites', ['name' => 'موقعي', 'url' => 'https://race.example.test', 'companyId' => $this->a->id]));
        $this->assertTrue($done);
        $r->assertRedirect();
        $this->assertStringContainsString('موقعُ السابق', json_encode(session('errors')?->all(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame(['موقعُ السابق'], DB::table('websites')->pluck('name')->all());
    }

    // ── التعاطل ──

    /** تعاطلٌ حقيقيٌّ: يمسك الأوّلَ ويطلب الثاني، والعمليّةُ الأخرى بالعكس */
    private function deadlock(): void
    {
        DB::table('companies')->where('id', $this->a->id)->update(['name_en' => 'مني']);
        $db = config('database.connections.' . config('database.default'));
        $env = ['DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'], 'DB_DATABASE' => $db['database'], 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => (string) $db['password']];
        $p = proc_open([PHP_BINARY, base_path('tests/Support/deadlock_worker.php'), $this->a->id, $this->b->id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env + array_filter(getenv(), 'is_string'));
        try {
            if (fgets($pipes[1]) !== "ready\n") $this->fail((string) stream_get_contents($pipes[2]));
            usleep(400_000);      // حتى ينتظر هو صفَّنا
            DB::table('companies')->where('id', $this->b->id)->update(['name_en' => 'مني']);
        } finally {
            proc_close($p);
        }
    }

    private function contract(): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('m.store', 'contracts'), $this->form('contracts', ['title' => 'عقدي', 'companyId' => $this->a->id]));
    }

    public function test_a_deadlock_is_tried_again_and_saved_once(): void
    {
        foreach ([false, true] as $swallowed) {
            Contract::query()->forceDelete();
            $times = 0;
            Contract::flushEventListeners();
            Contract::clearBootedModels();
            Contract::created(function () use (&$times, $swallowed) {
                if (++$times > 1) return;
                try {
                    $this->deadlock();
                } catch (\Illuminate\Database\QueryException $e) {
                    $this->assertStringContainsString('1213', $e->getMessage());
                    if (! $swallowed) throw $e;      // وأثرٌ جانبيٌّ يبتلعه: مسارُ عملٍ لا يُسقط ما أطلقه
                }
            });
            $this->actingAs(User::where('email', 'p@test.local')->first() ?? $this->person());
            $this->contract()->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('err');
            $this->assertSame([2, 1], [$times, Contract::where('title', 'عقدي')->count()], $swallowed ? 'ابتُلع' : 'رُمي');
            $this->assertSame(1, DB::table('audits')->where('module', 'contracts')->where('record_id', Contract::sole()->id)->where('action', 'إضافة')->count());
        }
    }

    /** ما رُفع في محاولةٍ أُلغيت يُمحى معها، ومن أكّد هويّتَه لا يُسأل ثانيةً وإن انقضت نافذتُه بين المحاولتين */
    public function test_a_retry_leaves_no_file_behind_and_asks_nothing_again(): void
    {
        Storage::fake('local');
        $times = 0;
        Contract::created(function (Contract $c) use (&$times) {
            StepUp::demand('contract');
            $phone = MobileSessionService::mobileStepUpFresh((new MobileSession)->forceFill(['id' => 'ms-1']), 'contract');
            $this->assertTrue($phone);
            $file = AttachmentService::attach('contracts', (string) $c->id, [UploadedFile::fake()->image('a.png')]);
            Storage::disk('local')->assertExists($file[0]->path);
            if (++$times > 1) return;
            $this->travel(20)->minutes();
            $this->deadlock();
        });
        MobileStepupGrant::create(['mobile_session_id' => 'ms-1', 'user_id' => $this->owner->id, 'purpose' => 'contract', 'method' => 'password', 'granted_at' => now(), 'expires_at' => now()->addMinutes(10)]);
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->actingAs($this->person());
        $this->contract()->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('err');
        $this->assertSame([2, 1], [$times, Contract::count()]);
        $this->assertSame([Attachment::sole()->path], Storage::disk('local')->allFiles());
        // والطلبُ التالي يُسأل كما كان
        $this->assertFalse(StepUp::fresh());
    }

    public function test_what_stays_deadlocked_is_said_and_nothing_is_saved(): void
    {
        $times = 0;
        Contract::created(function () use (&$times) {
            $times++;
            throw new DeadlockException('Deadlock found when trying to get lock');
        });
        $u = $this->person();
        $this->actingAs($u)->contract()->assertRedirect()->assertSessionHas('err', OneWrite::BUSY);
        $this->assertSame([3, 0], [$times, Contract::count()]);
        $this->postJson('/api/v1/contracts', $this->form('contracts', ['title' => 'عقدي', 'companyId' => $this->a->id]), ['Authorization' => 'Bearer ' . $this->apiToken($u)])
            ->assertStatus(409)->assertJsonPath('message', OneWrite::BUSY);
        $this->assertSame([6, 0], [$times, Contract::count()]);
    }

    /** في دفعةٍ يذهب بالتعاطل ما قبله: لا يُقال إنّه حُفظ، بل تُعاد كلُّها */
    public function test_a_deadlock_in_a_batch_does_not_lose_what_came_before(): void
    {
        $ids = [];
        foreach (['أ', 'ب', 'ج'] as $t) $ids[] = \App\Models\Task::create(['title' => $t, 'status' => 'جديدة', 'company_id' => $this->a->id])->id;
        $n = 0;
        \App\Models\Task::updated(function () use (&$n) {
            if (++$n === 2) $this->deadlock();
        });
        $this->actingAs($this->person())->post(route('m.bulk', 'tasks'), ['do' => 'status', 'ids' => $ids, 'status' => 'قيد التنفيذ'])->assertSessionHas('ok')->assertSessionMissing('err');
        $this->assertSame(3, DB::table('tasks')->where('status', 'قيد التنفيذ')->count());
        $this->assertSame(5, $n);
    }

    /** ولمن لا يحدّه شيءٌ لا معاملةَ، وللمعاملة وحدَها هذا العزل */
    public function test_only_that_transaction_reads_what_others_commit(): void
    {
        $sees = function (): array {
            $was = DB::table('companies')->count();
            $this->rival('companies', ['name_ar' => 'جديدة', 'status' => 'نشطة']);

            return [$was, DB::table('companies')->count()];
        };
        [$was, $now] = OneWrite::run($sees);
        $this->assertSame($was + 1, $now);
        [$was, $now] = DB::transaction($sees);
        $this->assertSame($was, $now, 'بقي العزلُ لما بعدها');
    }
}
