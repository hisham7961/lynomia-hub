<?php

namespace Tests\Feature\AiHub;

use App\Models\AiCommitment;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\Company;
use App\Models\ComplianceItem;
use App\Models\HubNotification;
use App\Models\KpiDef;
use App\Models\Project;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Ai\Brief\BriefSections;
use App\Support\Ai\Brief\ExecBrief;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\ActionCenter;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Proof;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** **C-039**: الأقسامُ تُحسب أوّلاً والنموذجُ يصوغ؛ قسمٌ تعذّر يُسمّى، وفشلُ الصياغة يُخرج النسخةَ الحسابيّة */
class ExecBriefSectionsTest extends TestCase
{
    use InteractsWithMobileAuth;
    use MirrorFixture;

    /** @var list<string> */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $reply = [];

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 12:00:00');
        $this->seedCore();
        Cache::flush();
        Http::fake(function ($req) {
            $this->sent[] = (string) $req->body();

            return Http::response($this->status === 200 ? LiteLlmFixtures::answer(json_encode($this->reply, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()) : ['error' => ['message' => 'down']], $this->status);
        });
    }

    private function aiOn(): void
    {
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        foreach (['ai.enabled', 'ai.probe_ok', 'ai.generation_ok'] as $k) Settings::put($k, '1', 'test');
        Settings::put('ai.probe_fp', AiGateway::fingerprint(), 'test');
        Settings::put('ai.generation_fp', AiGateway::fingerprint(), 'test');
        FeatureRegistry::flush();
        AiProfiles::seed();
        $provider = AiProvider::create(['catalog_key' => 'openai', 'label' => 'مزوّد', 'enabled' => true, 'credential_name' => 'hub-ebs', 'credential_state' => 'configured']);
        $model = AiModel::create(['provider_id' => $provider->id, 'litellm_model_name' => 'hub-general', 'upstream_model' => 'fake/hub-general', 'display_name' => 'hub-general', 'enabled' => true, 'health' => 'UNKNOWN',
            'capabilities' => ['chat' => ['v' => true, 'src' => 'litellm']], 'limits' => ['context_window' => ['v' => 32000, 'src' => 'litellm']], 'params' => [],
            'pricing' => ['input_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', 'general')->firstOrFail(), $model);
        $this->hubSetting('reports.project_digest_profile', 'general');
    }

    /** فاتورةٌ متأخرة ⇒ تنبيهٌ حرجٌ يذكر 813.5 */
    private function overdue(string $partner = 'عميلٌ متعثّر', string $total = '813.5'): string
    {
        DB::table('fin_documents')->insert(['id' => $id = (string) Str::uuid(), 'doc_no' => 'INV-1', 'kind' => 'فاتورة مبيعات', 'partner' => $partner, 'total' => $total, 'paid' => 0,
            'due' => now()->subDays(70)->toDateString(), 'state' => 'متأخرة', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** شركتان لكلٍّ حسابُه بالمعرّفات نفسِها، وربحُ كلٍّ منهما في نوفمبر غيرُ الآخر @return array{0: Company, 1: Company} */
    private function books(): array
    {
        $out = [];
        foreach ([['ألِف', '900', '500'], ['باء', '70', '100']] as [$name, $now, $was]) {
            $c = Company::create(['name_ar' => $name]);
            foreach ([MirrorScope::FEATURE, MirrorScope::AREAS['books']['feature']] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
            $s = $this->source($c, 'KWD');
            $this->synced($s, $name === 'ألِف' ? '2026-12-31 08:30:00' : '2026-12-20 06:00:00');
            $this->booksOn($c, $s, '2026-12-31 08:30:00');
            foreach ([12 => 'asset_receivable', 40 => 'income'] as $id => $kind) DB::table('odoo_accounts')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $id, 'code' => (string) $id, 'name' => $kind, 'kind' => $kind]);
            foreach (['2025-01-05' => '1', '2026-10-10' => $was, '2026-11-10' => $now] as $day => $v) {
                foreach ([[12, $v, '0'], [40, '0', $v]] as [$acc, $d, $k]) DB::table('odoo_ledger_lines')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $this->seq++,
                    'move_odoo_id' => 1, 'move_name' => 'MOV1', 'move_type' => 'entry', 'state' => 'posted', 'account_odoo_id' => $acc, 'entry_day' => $day, 'currency_code' => 'KWD', 'debit' => $d, 'credit' => $k]);
            }
            $out[] = $c;
        }

        return $out;
    }

    /** يكسر قراءةَ قسمٍ بعينه */
    private function breaks(string $section): void
    {
        $this->app->bind(BriefSections::class, fn () => new class($section) extends BriefSections {
            public function __construct(private readonly string $bad) {}

            protected function section(string $key, User $u): ?array
            {
                return $key === $this->bad ? throw new \RuntimeException('سقط') : parent::section($key, $u);
            }
        });
    }

    /** أقسامٌ بنصِّها، و`null` قسمٌ تعذّرت قراءتُه؛ وما سواها كما هو @param array<string, ?array<string, mixed>> $given */
    private function reads(array $given): void
    {
        $this->app->bind(BriefSections::class, fn () => new class($given) extends BriefSections {
            /** @param array<string, ?array<string, mixed>> $given */
            public function __construct(private readonly array $given) {}

            protected function section(string $key, User $u): ?array
            {
                if (! array_key_exists($key, $this->given)) return parent::section($key, $u);

                return $this->given[$key] ?? throw new \RuntimeException('سقط');
            }
        });
    }

    /** @return array<string, array<string, mixed>> بمفاتيحها */
    private function sections(): array
    {
        return array_column(ExecBrief::shown($this->owner)['sections'], null, 'key');
    }

    public function test_قسمٌ_يتعطّل_فيصدر_الموجزُ_ويسمّيه(): void
    {
        $this->aiOn();
        $this->overdue();
        $this->books();
        $this->reply = ['items' => [['n' => 1, 'title' => 'حصّل المتأخّر', 'why' => 'تأخّر 70 يوماً', 'decision' => 'كلّف من يتابعه']]];
        $this->breaks('profit');
        $r = ExecBrief::build($this->owner);
        $this->assertSame([null, ['الربح في الدفاتر، الشهرَ الماضي']], [$r['code'], $r['missing']]);
        $s = $this->sections();
        $this->assertSame(['failed', []], [$s['profit']['state'], $s['profit']['lines']]);
        $this->assertSame('ok', $s['data']['state'], 'وما بعدَه حُسب');
        $this->assertCount(1, ExecBrief::shown($this->owner)['items']);
        $page = $this->actingAs($this->owner)->get(route('ai.brief'))->assertOk();
        $page->assertSee('تعذّرت قراءةُ: الربح في الدفاتر، الشهرَ الماضي.')->assertSee('حصّل المتأخّر')->assertSee('تعذّرت قراءتُه')->assertDontSee('سقط');
    }

    public function test_ومصدرٌ_سقط_داخلَ_التنبيهات_يُسمّى_ولا_يُقرأ_لا_شيء(): void
    {
        $this->overdue();
        $this->assertSame([], ExecBrief::build($this->owner)['missing']);
        $this->assertStringContainsString('عميلٌ متعثّر', json_encode(ExecBrief::shown($this->owner)['items'], JSON_UNESCAPED_UNICODE));

        $down = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$down) {
            if ($down && str_contains($sql, 'fin_documents') && str_contains($sql, 'due')) throw new \RuntimeException('القاعدةُ لا تجيب');
        });
        $r = ExecBrief::build($this->owner);
        $down = false;
        $this->assertContains('المستحقّات المتأخرة', $r['missing']);
        $this->assertSame('partial', $this->sections()['signals']['state']);
        $this->actingAs($this->owner)->get(route('ai.brief'))->assertOk()->assertSee('ينقصه: ')->assertSee('المستحقّات المتأخرة');
    }

    /** لا تنبيهَ ولا اقتراح: لا شيءَ يُصاغ، فلا يُدفع ثمنُ نداءٍ ولا يُقال إنّ الصياغةَ فشلت */
    public function test_ولا_نداءَ_حين_لا_شيءَ_يُصاغ(): void
    {
        $this->aiOn();
        $this->reads(['signals' => ['says' => 'لا تنبيهَ مفتوحاً']]);
        $this->assertNull(ExecBrief::build($this->owner)['code']);
        $this->assertSame([], $this->sent);
        $b = ExecBrief::shown($this->owner);
        $this->assertSame([false, null, []], [$b['phrased'], $b['why'], $b['items']]);
        $this->actingAs($this->owner)->get(route('ai.brief'))->assertOk()->assertSee('لا تنبيهَ مفتوحاً')->assertDontSee('بلا صياغةٍ من النموذج')->assertDontSee('🤖 صياغةُ النموذج');
    }

    /** ما لم يُقرأ لا يُقال عنه «لا شيء»، لا في الصفحة ولا في الإشعار */
    public function test_وما_لم_يُقرأ_لا_يُقال_عنه_لا_شيء(): void
    {
        $this->hubSetting('ai.exec_brief', '1');
        $this->reads(['signals' => null]);
        ExecBrief::run();
        $said = fn (): string => (string) HubNotification::query()->where('kind', ExecBrief::KIND)->orderByDesc('id')->value('text');
        $this->assertSame('🗓️ موجزُ الأسبوع جاهز. وتعذّرت قراءةُ: التنبيهات. افتحه من «موجز الأسبوع».', $said());

        // وقسمٌ قُرئ بعضُه: سقطت مصادرُ التنبيهات كلُّها، ومن الصندوق مصدر
        $this->reads([]);
        foreach (['signals' => ['', 'لا تنبيهَ مفتوحاً فيما قُرئ'], 'waiting' => ['internal_requests', 'لا شيءَ ينتظرك فيما قُرئ']] as $section => [$table, $says]) {
            $down = true;
            DB::connection()->beforeExecuting(function (string $sql) use (&$down, $table) {
                if ($down && str_starts_with($sql, 'select') && str_contains($sql, $table) && ! str_contains($sql, 'exec_briefs')) throw new \RuntimeException('القاعدةُ لا تجيب');
            });
            Cache::flush();
            ExecBrief::build($this->owner);
            $down = false;
            $this->assertSame(['partial', $says], [$this->sections()[$section]['state'], $this->sections()[$section]['says']]);
        }

        // ومصدرٌ بلغ سقفَه: العددُ حدٌّ أدنى
        for ($i = 0; $i < 21; $i++) Ticket::create(['subject' => "تذكرة {$i}", 'assignee_id' => $this->owner->id, 'status' => 'جديدة']);
        Cache::flush();
        ExecBrief::build($this->owner);
        $this->assertSame('20 أمراً على الأقلّ', $this->sections()['waiting']['says']);
    }

    /** تذكرةٌ قديمةٌ متأخّرةٌ في «صندوقي» ولا موعدَ لها، فلا يُقال إن موعدَها فات */
    public function test_وما_طال_انتظارُه_متأخّرٌ_لا_فائتُ_الموعد(): void
    {
        foreach ([5, 0] as $days) {
            $t = Ticket::create(['subject' => "تذكرةٌ منذ {$days}", 'assignee_id' => $this->owner->id, 'status' => 'جديدة']);
            DB::table('tickets')->where('id', $t->id)->update(['created_at' => now()->subDays($days)]);
        }
        Cache::flush();
        ExecBrief::build($this->owner);
        $this->assertSame('أمران، والمتأخّرُ منها 1', $this->sections()['waiting']['says']);
    }

    /** حدُّ إعادةِ البناء (أربعٌ في عشر دقائق) لها وحدَها، يجمع الويبَ والجوال: لا يملؤه نبضُ محادثةٍ مفتوحة */
    public function test_حدُّ_إعادةِ_البناء_لا_يختلط_بحدِّ_غيرها(): void
    {
        $this->actingAs($this->owner);
        for ($i = 0; $i < 5; $i++) $this->get(route('dm.since', $this->employee->id))->assertOk();
        for ($i = 0; $i < 4; $i++) $this->post(route('ai.brief.refresh'))->assertRedirect();
        $this->post(route('ai.brief.refresh'))->assertStatus(429);
        $this->withHeaders($this->bearer($this->mobileLogin($this->owner)['access_token']))->postJson('/api/mobile/v1/ops/brief')->assertStatus(429);
    }

    public function test_والمنعُ_ليس_تعذّراً_فلا_يُذكر(): void
    {
        $this->actingAs($this->employee);
        $this->assertSame([], ActionCenter::signals(true)['failed'], 'ما ليس له لا يُقال إنه تعذّر');
    }

    /** @return array<string, array{0: \Closure(self): void, 1: string, 2: int}> */
    public static function phrasingFails(): array
    {
        return [
            'الذكاءُ مطفأ' => [fn (self $t) => null, 'UNAVAILABLE', 0],
            'المزوّدُ لا يجيب' => [function (self $t) { $t->aiOn(); $t->status = 500; }, 'GATEWAY_FAILURE', 1],
            'ردٌّ بلا بنود' => [function (self $t) { $t->aiOn(); $t->reply = ['items' => []]; }, 'MALFORMED_MODEL_RESPONSE', 1],
            'لا نموذجَ للغرض' => [function (self $t) { $t->aiOn(); $t->hubSetting('reports.project_digest_profile', 'none'); }, 'MODEL_UNAVAILABLE', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('phrasingFails')]
    public function test_وفشلُ_الصياغة_يُخرج_النسخةَ_الحسابيّة(\Closure $given, string $code, int $calls): void
    {
        $given($this);
        $id = $this->overdue();
        $r = ExecBrief::build($this->owner);
        $this->assertSame([$code, $calls], [$r['code'], count($this->sent)]);
        $this->assertSame($calls, DB::table('ai_usage_events')->count(), 'بلا نداءٍ لا صفَّ في الدفتر');

        $b = ExecBrief::shown($this->owner);
        $this->assertFalse($b['phrased']);
        $late = array_values(array_filter($b['items'], fn (array $i) => str_contains($i['title'], 'عميلٌ متعثّر')));
        $this->assertSame(['حرج', route('m.show', ['fin', $id]), ''], [$late[0]['sev'], $late[0]['url'], $late[0]['decision']]);
        $this->assertStringContainsString('813.5', $late[0]['why']);
        $rank = array_map(fn (array $i) => ActionCenter::RANK[$i['sev']], $b['items']);
        $sorted = $rank;
        rsort($sorted);
        $this->assertSame($sorted, $rank, 'الأشدُّ أوّلاً');
        $page = $this->actingAs($this->owner)->get(route('ai.brief'))->assertOk()->assertSee('بلا صياغةٍ من النموذج')->assertSee('عميلٌ متعثّر')->assertDontSee($code);
        $this->assertStringNotContainsString('🤖 صياغةُ النموذج', $page->getContent());
    }

    public function test_والأرقامُ_من_محرّكاتها_لكلِّ_شركةٍ_وعمرُها_معها(): void
    {
        [$a, $b] = $this->books();
        ExecBrief::build($this->owner);
        $s = $this->sections();
        $texts = array_column($s['profit']['lines'], 'text');
        $this->assertSame([
            "ألِف: \u{2066}900.000\u{2069} د.ك، أكثرُ من الشهر الذي قبله بـ\u{2066}400.000\u{2069} د.ك. البياناتُ حتى 2026-12-31 11:30",
            "باء: \u{2066}70.000\u{2069} د.ك، أقلُّ من الشهر الذي قبله بـ\u{2066}30.000\u{2069} د.ك. البياناتُ حتى 2026-12-31 11:30",
        ], $texts);
        $this->actingAs($this->owner)->get($s['profit']['lines'][0]['url'])->assertOk()->assertSee('900.000');
        $this->assertSame(['4 مجالات بحاجةٍ إلى نظر', array_map(fn (string $x) => "باء، {$x}: توقّف التحديث، آخرُ ما وصل 2026-12-20 09:00", ['أوامر البيع', 'الفواتير', 'الأصناف', 'العملاء'])], [$s['data']['says'], array_column($s['data']['lines'], 'text')]);

        // أُوقفت القدرة: ما حُفظ لا يبقى، والموجزُ الجديد لا يعدّه ناقصاً
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $b->id, false, 'إيقاف');
        $this->assertArrayNotHasKey('profit', $this->sections());
        ExecBrief::build($this->owner);
        $this->assertCount(1, $this->sections()['profit']['lines']);
        $this->assertSame([], ExecBrief::shown($this->owner)['missing']);
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $a->id, false, 'إيقاف');
        $this->assertSame([], ExecBrief::build($this->owner)['missing']);
        $this->assertArrayNotHasKey('profit', $this->sections(), 'غيرُ المفعَّل ليس ناقصاً');
    }

    public function test_ولا_يُرسل_إلى_النموذج_مالُ_الدفاتر_ولا_حالُ_البيانات(): void
    {
        $this->aiOn();
        $this->overdue();
        $this->books();
        $this->reply = ['items' => [['n' => 1, 'title' => 'حصّل المتأخّر', 'why' => 'x', 'decision' => 'y']]];
        ExecBrief::build($this->owner);
        $this->assertCount(1, $this->sent);
        $body = stripslashes((string) json_encode(json_decode($this->sent[0], true), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('عميلٌ متعثّر', $body);
        foreach (['ألِف', 'باء', '900.000', '2026-12-20', 'توقّف التحديث', 'الدفاتر'] as $kept) $this->assertStringNotContainsString($kept, $body, $kept);
    }

    public function test_ورقمٌ_لم_يُرسل_إليه_لا_يظهر_وإشارةٌ_لا_تتكرّر(): void
    {
        $this->aiOn();
        $this->overdue();
        $n = null;
        foreach (array_values($this->ownersSignals()) as $i => $s) if (str_contains($s['title'], 'عميلٌ متعثّر')) $n = $i + 1;
        $this->assertNotNull($n);
        $this->reply = ['items' => [
            ['n' => $n, 'title' => 'حصّل 9,450 ديناراً من عميلٍ متعثّر', 'why' => 'تأخّر', 'decision' => 'اتصل به'],
            ['n' => $n, 'title' => 'الأمرُ نفسُه مرّةً أخرى', 'why' => 'x', 'decision' => 'y'],
            ['n' => null, 'title' => 'وفّرنا 12,000 دينار هذا الأسبوع', 'why' => 'x', 'decision' => 'y'],
            ['n' => null, 'title' => 'راجع خطّةَ الربع', 'why' => 'x', 'decision' => 'y'],
        ]];
        ExecBrief::build($this->owner);
        $b = ExecBrief::shown($this->owner);
        $this->assertTrue($b['phrased']);
        $this->assertSame(['💸' => false, 'n' => 2], ['💸' => str_contains(json_encode($b['items'], JSON_UNESCAPED_UNICODE), '9,450'), 'n' => count($b['items'])]);
        $this->assertStringContainsString('مستحق متأخر: عميلٌ متعثّر', $b['items'][0]['title'], 'عاد البندُ بنصِّ إشارته');
        $this->assertSame('راجع خطّةَ الربع', $b['items'][1]['title']);
    }

    /** @return list<array<string, mixed>> */
    private function ownersSignals(): array
    {
        Auth::setUser($this->owner);
        $r = (new BriefSections())->read($this->owner)['signals'];
        Auth::forgetUser();

        return $r;
    }

    public function test_وإشعارٌ_واحدٌ_في_الأسبوع_يسمّي_الناقص_ولو_أُعيد_البناء(): void
    {
        $this->hubSetting('ai.exec_brief', '1');
        $this->breaks('waiting');
        $r = ExecBrief::run();
        $this->assertSame([1, 1, 'UNAVAILABLE'], [$r['built'], $r['notified'], $r['code']]);
        $said = HubNotification::query()->where('kind', ExecBrief::KIND)->pluck('text')->all();
        $this->assertCount(1, $said);
        $this->assertStringContainsString('وتعذّرت قراءةُ: ما ينتظرك أنت', $said[0]);

        $this->aiOn();
        $this->reply = ['items' => [['n' => null, 'title' => 'راجع خطّةَ الربع', 'why' => 'x', 'decision' => 'y']]];
        $this->assertSame([1, 0], array_values(array_intersect_key(ExecBrief::run(), ['built' => 1, 'notified' => 1])), 'صيغ بعد أن صدر بلا صياغة، بلا إشعارٍ ثانٍ');
        $this->assertTrue(ExecBrief::shown($this->owner)['phrased']);
        $this->assertSame(0, ExecBrief::run()['built'], 'وما صيغ لا يُعاد');
    }

    public function test_وعلى_الجوال_الموجزُ_نفسُه_للمالك_وحدَه_وبلا_روابط_ويب(): void
    {
        $id = $this->overdue();
        $this->books();
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->owner)['access_token']));
        $h->getJson('/api/mobile/v1/ops/brief')->assertOk()->assertJsonPath('data.brief', null);
        $j = $h->postJson('/api/mobile/v1/ops/brief')->assertOk()->json('data.brief');
        $this->assertFalse($j['phrased']);
        $this->assertSame($j, $h->getJson('/api/mobile/v1/ops/brief')->assertOk()->json('data.brief'));
        $late = array_values(array_filter($j['items'], fn (array $i) => str_contains($i['title'], 'عميلٌ متعثّر')))[0];
        $this->assertSame(['fin', $id, 'show'], [$late['target']['module'], $late['target']['id'], $late['target']['action']]);
        $profit = array_column($j['sections'], null, 'key')['profit'];
        $this->assertSame('books', $profit['lines'][0]['screen']['name']);
        $this->assertStringNotContainsString('http', json_encode($j, JSON_UNESCAPED_SLASHES));
        $this->assertTrue($h->getJson('/api/mobile/v1/ops/overview')->json('data.access.brief'));

        $this->app['auth']->forgetGuards();
        $e = $this->withHeaders($this->bearer($this->mobileLogin($this->employee)['access_token']));
        $e->getJson('/api/mobile/v1/ops/brief')->assertStatus(403);
        $e->postJson('/api/mobile/v1/ops/brief')->assertStatus(403);
        $this->assertFalse($e->getJson('/api/mobile/v1/ops/overview')->json('data.access.brief'));
    }

    public function test_وصندوقٌ_سقط_أحدُ_مصادره_يُسمّى_مصدرُه(): void
    {
        $down = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$down) {
            if ($down && str_contains($sql, 'internal_requests')) throw new \RuntimeException('القاعدةُ لا تجيب');
        });
        Cache::flush();
        $r = ExecBrief::build($this->owner);
        $down = false;
        $this->assertContains(Inbox::SOURCES['requests'][0], $r['missing']);
        $this->assertSame('partial', $this->sections()['waiting']['state']);
    }

    /** لكلِّ عددٍ صيغتُه، والنصُّ كما يُقرأ: حرفٌ يُقصّ نصفُه يُسقط الأقسامَ كلَّها من الحفظ */
    public function test_وقسمُ_الالتزامات_يقول_ما_فات_وما_اقترب_وما_لا_يُعرف_حالُه(): void
    {
        Storage::fake('local');
        [$a, $b] = [Company::create(['name_ar' => 'ألِف']), Company::create(['name_ar' => 'باء'])];
        foreach ([$a, $b] as $c) CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $c->id, true, 'تجربة');
        ExecBrief::build($this->owner);
        $this->assertSame(['لا موعدَ فات ولا اقترب', []], [$this->sections()['duties']['says'], $this->sections()['duties']['lines']]);

        $add = fn (Company $c, ?string $due) => ComplianceItem::create(['title' => 'رخصة', 'kind' => 'ضريبة', 'company_id' => $c->id, 'status' => 'مطلوب إجراء', 'due' => $due]);
        foreach (['2026-10-01', '2026-11-01', '2026-12-01'] as $due) $add($a, $due);
        $add($b, null);
        ExecBrief::build($this->owner);
        $this->assertSame(['المتأخّر: 3 التزامات، وما لا نعرف حالَه: التزام واحد', ['ألِف: المتأخّر: 3 التزامات']], [$this->sections()['duties']['says'], array_column($this->sections()['duties']['lines'], 'text')]);

        // ودليلٌ ينتهي بعد أسبوعين يقترب موعدُه، ولا شيءَ متأخّراً في شركته
        foreach ([1, 2] as $i) Proof::upload($this->owner, 'compliance', $add($b, '2027-12-01'), UploadedFile::fake()->createWithContent("د{$i}.pdf", "%PDF-1.4\n{$i}"), ['valid_until' => '2027-01-14']);
        ExecBrief::build($this->owner);
        $this->assertSame(['المتأخّر: 3 التزامات، وما يقترب موعدُه: التزامان، وما لا نعرف حالَه: التزام واحد',
            ['ألِف: المتأخّر: 3 التزامات', 'باء: ما يقترب موعدُه: التزامان، وما لا نعرف حالَه: التزام واحد']],
            [$this->sections()['duties']['says'], array_column($this->sections()['duties']['lines'], 'text')]);
        $this->actingAs($this->owner)->get(route('ai.brief'))->assertOk()->assertSee('المتأخّر: 3 التزامات');
    }

    public function test_وأقسامُ_المؤشّرات_والمخاطر_وما_ينتظر_من_المساعد_بنصِّها(): void
    {
        KpiDef::create(['name' => 'مشاريعُ جارية', 'unit' => 'مشروع', 'target' => 500, 'good' => 'up', 'formula' => ['a' => ['agg' => 'count', 'module' => 'projects', 'col' => null, 'st' => 'قيد التنفيذ'], 'combine' => 'none'], 'sort' => 0]);
        $project = Project::create(['name' => 'بوابة الدفع', 'status' => 'قيد التنفيذ']);
        DB::table('project_understanding')->insert(['id' => (string) Str::uuid(), 'project_id' => $project->id, 'sections' => json_encode(['risks' => ['المورّدُ لم يُسلّم', 'خطرٌ ثانٍ']], JSON_UNESCAPED_UNICODE), 'status' => 'ok', 'created_at' => now(), 'updated_at' => now()]);
        $task = Task::create(['title' => 'ربط بوابة الدفع', 'status' => 'قيد التنفيذ', 'progress' => 40, 'project_id' => $project->id, 'assignee_id' => $this->employee->id]);
        $report = WorkUpdate::create(['project_id' => $project->id, 'task_id' => $task->id, 'work_date' => now()->toDateString(), 'done' => 'أنهيتُ ربطَ واجهة الدفع مع البنك واختبرتُ ثلاث عمليات ناجحة']);
        $this->assertTrue(ProposalService::propose('task_progress', (string) $task->id, 80, 'التقريرُ يذكر إنهاءَ الربط', [['module' => 'updates', 'record_id' => (string) $report->id, 'quote' => 'أنهيتُ ربطَ واجهة الدفع مع البنك']], 85, 'test')['ok']);
        AiCommitment::create(['user_id' => $this->employee->id, 'what' => 'إنهاء الربط', 'source_id' => $report->id, 'said_on' => '2026-12-20', 'due_on' => '2026-12-21', 'status' => 'escalated', 'dedupe' => Str::random(40)]);
        ExecBrief::build($this->owner);
        $s = array_map(fn (array $x) => [$x['state'], $x['says'], array_column($x['lines'], 'text')], $this->sections());
        $this->assertSame(['ok', 'مؤشّر واحد خارجَ الهدف', ['مشاريعُ جارية']], $s['kpis']);
        $this->assertSame(['ok', 'ما في ملفّه خطر: مشروع واحد', ['بوابة الدفع: المورّدُ لم يُسلّم']], $s['risks']);
        $this->assertSame(['ok', null, ['اقتراح واحد بانتظار قرارك', 'وعودٌ لم يُجب عنها أصحابُها ووصلت إلى مديريهم: 1']], $s['assistant']);

        // ومؤشّرٌ لا يُحسب (قسمةٌ على صفر) لا يُسكت عنه
        KpiDef::query()->delete();
        KpiDef::create(['name' => 'نسبةٌ بلا مقام', 'unit' => '%', 'target' => 50, 'good' => 'up', 'sort' => 0,
            'formula' => ['a' => ['agg' => 'count', 'module' => 'projects', 'col' => null, 'st' => null], 'b' => ['agg' => 'count', 'module' => 'tickets', 'col' => null, 'st' => null], 'combine' => 'ratio']]);
        ExecBrief::build($this->owner);
        $this->assertSame('لا مؤشّرَ خارجَ هدفه، وما لا يُحسب منها: مؤشّر واحد', $this->sections()['kpis']['says']);
    }

    public function test_وحرفٌ_معطوبٌ_في_قسمٍ_لا_يُسقط_الأقسامَ_كلَّها(): void
    {
        $this->app->bind(BriefSections::class, fn () => new class extends BriefSections {
            protected function section(string $key, User $u): ?array
            {
                return $key === 'kpis' ? ['says' => "\xD9 معطوب"] : parent::section($key, $u);
            }
        });
        ExecBrief::build($this->owner);
        $this->assertStringContainsString('معطوب', $this->sections()['kpis']['says']);
        $this->assertSame('ok', $this->sections()['waiting']['state']);
    }
}
