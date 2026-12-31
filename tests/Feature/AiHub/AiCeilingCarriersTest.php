<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Assist\DraftAssistant;
use App\Support\Ai\Brain\Brain;
use App\Support\Ai\Brief\ExecBrief;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\OutboundPolicy;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** (C-013) من يحمل أكثرَ من درجة ميزته يعلنها قبل النداء: الفهرسُ بحقله، والمسودةُ بسجلّها، والموجزُ بإشاراته */
class AiCeilingCarriersTest extends AiGuardCase
{
    private Company $co;

    protected function setUp(): void
    {
        parent::setUp();
        $this->co = Company::create(['name_ar' => 'ألِف']);
        $this->second->forceFill(['enabled' => false])->save();   // نموذجٌ واحدٌ في السلسلة: لا بديلَ يستر
    }

    // ── البحث بالمعنى ──

    private function embedder(string $provider, string $name): void
    {
        $m = AiModel::create(['provider_id' => $provider, 'litellm_model_name' => $name, 'upstream_model' => 'fake/' . $name, 'display_name' => $name,
            'enabled' => true, 'health' => 'UNKNOWN', 'params' => [], 'limits' => [], 'capabilities' => ['embeddings' => ['v' => true, 'src' => 'litellm']],
            'pricing' => ['input_per_1k' => ['v' => 0.0001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', 'embedding')->firstOrFail(), $m);
    }

    private function embedding(): void
    {
        $this->embedder((string) $this->first->id, 'hub-embed');
        Settings::put('brain.enabled', '1', 'test');
        Settings::put('brain.scope', 'all', 'test');
        $this->answers(fn ($req, $n) => Http::response(['object' => 'list', 'model' => 'hub-embed', 'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
            'data' => array_map(fn ($i) => ['index' => $i, 'embedding' => [1.0, 0.1 * $i]], array_keys((array) (end($this->sent)['input'] ?? [])))]));
    }

    public function test_الفهرسُ_لا_يُرسل_حقلاً_فوق_السقف_ويقول_ما_تركه(): void
    {
        $this->embedding();
        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('decisions')->insert(['id' => (string) Str::uuid(), 'title' => 'اعتماد مورّد التغليف', 'company_id' => $this->co->id] + $now);
        $emp = (string) Str::uuid();
        DB::table('employees')->insert(['id' => $emp, 'name' => 'موظف', 'company_id' => $this->co->id] + $now);
        DB::table('leave_requests')->insert(['id' => (string) Str::uuid(), 'emp_id' => $emp, 'type' => 'مرضية', 'date_from' => '2027-01-02', 'date_to' => '2027-01-05', 'reason' => 'عملية جراحية 771234'] + $now);

        // بلا سقفٍ: كلاهما كما كان
        $this->assertSame([], Brain::index()['withheld']);
        $this->assertStringContainsString('771234', (string) json_encode($this->sent));
        $before = DB::table('ai_embeddings')->where('module', 'leaves')->count();
        $this->assertGreaterThan(0, $before);

        $this->ceiling($this->first, C::CONFIDENTIAL);
        $this->sent = [];
        DB::table('decisions')->update(['title' => 'اعتماد مورّد التعبئة']);
        DB::table('leave_requests')->update(['reason' => 'موعد علاج 771235']);
        $r = Brain::index();
        $this->assertNull($r['stopped'], (string) $r['stopped']);
        $this->assertContains('leaves.reason', $r['withheld']);
        $this->assertNotContains('decisions.title', $r['withheld']);
        $out = (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('التعبئة', $out, 'وما معه في الجولة لا يُحبس');
        $this->assertStringNotContainsString('771235', $out);
        $this->assertSame(0, DB::table('ai_embeddings')->where('module', 'leaves')->count(), 'ومقطعٌ قديمٌ لن يُحدَّث لا يبقى');
        $row = json_decode((string) DB::table('audits')->where('action', OutboundPolicy::REFUSED)->orderByDesc('id')->value('after'), true);
        $this->assertContains('leaves.reason', $row['fields']);

        $this->sent = [];
        $this->assertSame(0, Brain::index()['embedded'], 'ولا يُعاد شيءٌ كلَّ جولة');
        $this->assertSame([], $this->sent);
    }

    /** سقفُ الأول «سري»: الإجازاتُ إلى الثاني، ولا تُرقّى إلى الأول كلَّ جولة */
    public function test_المقيدُ_يُفهرَس_بالنموذج_الذي_يحمله(): void
    {
        $this->embedding();
        $this->second->forceFill(['enabled' => true])->save();
        $this->embedder((string) $this->second->id, 'hub-embed-2');
        $this->ceiling($this->first, C::CONFIDENTIAL);
        $emp = (string) Str::uuid();
        DB::table('employees')->insert(['id' => $emp, 'name' => 'موظف', 'company_id' => $this->co->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('leave_requests')->insert(['id' => (string) Str::uuid(), 'emp_id' => $emp, 'type' => 'مرضية', 'date_from' => '2027-01-02', 'date_to' => '2027-01-05', 'reason' => 'عملية جراحية 771234', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame([], Brain::index()['withheld']);
        $to = array_column(array_filter($this->sent, fn ($b) => str_contains((string) json_encode($b), '771234')), 'model');
        $this->assertSame(['hub-embed-2'], $to);
        $this->sent = [];
        Brain::index();
        $this->assertStringNotContainsString('771234', (string) json_encode($this->sent));
    }

    public function test_مزوّدُ_تضمينٍ_لا_يحمل_السؤالَ_لا_يُفهرَس_عنده_ولا_يُبحث(): void
    {
        $this->embedding();
        $this->ceiling($this->first, C::INTERNAL);
        $this->assertStringContainsString('أدنى من «سري»', (string) Brain::whyNot());
        $this->assertSame((string) Brain::whyNot(), Brain::index()['stopped']);
        $this->assertFalse(Brain::search($this->owner, 'مورّد التغليف')['ok']);
        $this->assertSame([], $this->sent);

        $this->ceiling($this->first, C::CONFIDENTIAL);
        $this->assertTrue(Brain::search($this->owner, 'مورّد التغليف')['ok']);
        $this->assertSame(AskFailures::ABOVE_CEILING, Brain::search($this->owner, 'صاحب الهاتف 0551234567')['code'], 'ورقمٌ شخصيٌّ في البحث مقيد');
        $this->assertCount(1, $this->sent);
    }

    // ── مساعد الصياغة ──

    public function test_المسودةُ_درجتُها_درجةُ_حقول_سجلّها(): void
    {
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1]])->all();
        $role = Role::create(['name' => 'صائغ', 'scope' => 'all', 'flags' => [AskPolicy::FLAG => 1], 'matrix' => $all]);
        $u = User::create(['name' => 'صائغ', 'email' => 'd@assist.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $ticket = fn (string $body) => tap((string) Str::uuid(), fn ($id) => DB::table('tickets')->insert(['id' => $id, 'subject' => 'الفاتورة لا تُطبع',
            'body' => $body, 'company_id' => $this->co->id, 'created_at' => now(), 'updated_at' => now()]));
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"items":[]}', LiteLlmFixtures::usage())));
        $this->ceiling($this->first, C::CONFIDENTIAL);

        $plain = DraftAssistant::draft($u, 'task', 'tickets', $ticket('الطباعة تتوقف عند الصفحة الثانية'));
        $this->assertNotSame(AskFailures::ABOVE_CEILING, $plain['code'] ?? null);
        $this->assertCount(1, $this->sent);

        $emp = (string) Str::uuid();
        DB::table('employees')->insert(['id' => $emp, 'name' => 'موظف', 'company_id' => $this->co->id, 'created_at' => now(), 'updated_at' => now()]);
        $leave = (string) Str::uuid();
        DB::table('leave_requests')->insert(['id' => $leave, 'emp_id' => $emp, 'type' => 'مرضية', 'date_from' => '2027-01-02', 'date_to' => '2027-01-05', 'reason' => 'عملية جراحية', 'created_at' => now(), 'updated_at' => now()]);
        $r = DraftAssistant::draft($u, 'task', 'leaves', $leave);
        $this->assertSame([false, AskFailures::ABOVE_CEILING], [$r['ok'], $r['code']]);
        $this->assertStringContainsString('سقف', (string) $r['message']);
        $this->assertCount(1, $this->sent, 'لم يغادر سببُ الإجازة');
    }

    // ── موجز الأسبوع ──

    public function test_إشارةٌ_عن_شخصٍ_ترفع_درجةَ_الموجز(): void
    {
        $this->hubSetting('ai.exec_brief', '1');
        $this->hubSetting('reports.project_digest_profile', 'general');
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"items":[{"n":null,"title":"راجع الميزانية","why":"x","decision":"y"}]}', LiteLlmFixtures::usage())));
        $this->ceiling($this->first, C::CONFIDENTIAL);
        $this->assertSame(1, ExecBrief::run(false, true)['built']);
        $this->assertCount(1, $this->sent);

        DB::table('employees')->insert(['id' => (string) Str::uuid(), 'name' => 'سالم', 'company_id' => $this->co->id, 'iqama_exp' => now()->addDays(3)->toDateString(),
            'status' => 'نشط', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();
        $r = ExecBrief::run(false, true);
        $this->assertSame([1, AskFailures::ABOVE_CEILING], [$r['built'], $r['code']], 'يصدر بنصِّ التنبيهات، ويُقال لماذا لم يُصَغ');
        $this->assertCount(1, $this->sent);
    }
}
