<?php

namespace Tests\Feature\Mobile;

use App\Contracts\AskGenerator;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\AskThread;
use App\Models\Company;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskFile;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\TestCase;

/**
 * **«اسأل Hub» على الجوال** (`/api/mobile/v1/ask*` · المرحلة ٢) — السطحُ نفسُه بحرّاسه نفسِها:
 * البابُ `canAsk`، والعميلُ محجوبٌ بالسياج، والخيوطُ لصاحبها وحدَه (غيرُه ٤٠٤)، والجوابُ المحفوظُ
 * يُعاد تحقّقُه، ولا مظروفَ ولا مفتاحَ ملاحظةٍ في الحمولة.
 */
class MobileAskTest extends TestCase
{
    use InteractsWithMobileAuth;
    use AssertsMobilePayload;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->company = Company::create(['name_ar' => 'شركةُ الجوال']);
        Project::create(['name' => 'مشروعُ الجوال', 'company_id' => $this->company->id]);
    }

    private function asker(bool $flag = true, array $extra = []): User
    {
        $modules = array_keys(config('hub.modules'));
        $matrix  = collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 0, 'e' => 0, 'd' => 0]])->all();
        $role = Role::create(['name' => 'سائلٌ ' . Str::random(5), 'scope' => 'all',
            'flags' => $flag ? [AskPolicy::FLAG => 1] : [], 'matrix' => $matrix]);

        return User::create(['name' => 'سائل', 'email' => Str::random(9) . '@mob.local',
            'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => [$this->company->id]] + $extra);
    }

    private function ready(): void
    {
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        Settings::put('ai.enabled', '1', 'test');
        Settings::put('ai.probe_ok', '1', 'test');
        Settings::put('ai.probe_fp', AiGateway::fingerprint(), 'test');
        Settings::put('ai.generation_ok', '1', 'test');
        Settings::put('ai.generation_fp', AiGateway::fingerprint(), 'test');

        // **ذاكرةُ سجلِّ القدراتِ تُبطَل بعد تغييرِ الإعدادات.**
        // `FeatureRegistry::resolveAll()` يحفظ نتيجتَه في ثابتٍ ساكن — وهو
        // الصوابُ في الإنتاج (طلبٌ واحدٌ لا يُعيد اشتقاقَ مئةِ قدرة)، لكنّه
        // **يعبر بين أصنافِ الاختبارِ في العمليّةِ الواحدة**: صنفٌ سابقٌ حسم
        // «ai.assistant» وبوّابتُه غيرُ مهيّأة، فتبقى مُطفأةً هنا مهما ضبطنا.
        \App\Support\Platform\FeatureRegistry::flush();

        AiProfiles::seed();

        $provider = AiProvider::create([
            'catalog_key' => 'openai', 'label' => 'مزوّدٌ وهميّ', 'enabled' => true,
            'credential_name' => 'hub-fake-' . substr(sha1((string) microtime(true)), 0, 10),
            'credential_state' => 'configured',
        ]);
        $model = AiModel::create([
            'provider_id' => $provider->id, 'litellm_model_name' => 'fake-chat',
            'upstream_model' => 'fake/fake-chat', 'display_name' => 'نموذجٌ وهميّ',
            'enabled' => true, 'health' => 'UNKNOWN',
            'capabilities' => [
                // **و`tools` معلَنةٌ لأنّ مسارَ المساعدِ كلَّه دورةُ أدوات** (المرحلة ٥ · W2)
                'chat'  => ['v' => true, 'src' => 'litellm'],
                'tools' => ['v' => true, 'src' => 'litellm'],
            ],
            'limits' => ['context_window' => ['v' => 32000, 'src' => 'litellm']],
            'params' => [],
            'pricing' => ['input_per_1k' => ['v' => 0.001, 'src' => 'litellm'],
                          'output_per_1k' => ['v' => 0.001, 'src' => 'litellm'],
                          'currency' => 'USD', 'unit' => 'per_1k_tokens'],
        ]);
        AiProfiles::attach(AiProfile::query()->where('key', AskPolicy::PROFILE)->firstOrFail(), $model);
    }

    private function bindAnswer(string $text): ScriptedGenerator
    {
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'projects']],
            ['kind' => 'answer', 'answer' => $text, 'sources' => [1]]]);
        $this->app->instance(AskGenerator::class, $gen);

        return $gen;
    }

    private function auth(User $u): array
    {
        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    public function test_عدسةُ_الشركة_في_الجوال_تضيّق_قراءاتِ_المساعد(): void
    {
        $other = Company::create(['name_ar' => 'شركةٌ ثانية']);
        Project::create(['name' => 'مشروعُ الثانية QWXZ-OTHER-CO', 'company_id' => $other->id]);
        $u = $this->asker();
        $u->companies = [$this->company->id, $other->id];
        $u->save();
        $this->actingAs($u);

        $all = \App\Support\Ai\Ask\AskTools::run('hub_list', ['module' => 'projects'], $u);
        $this->assertCount(2, $all['rows'], 'بلا عدسةٍ: كلُّ ما في نطاقه');

        // ما يضعه `MobileContext` بعد التحقّق من الترويسة
        request()->attributes->set('mobile_company', $this->company->id);
        $narrow = \App\Support\Ai\Ask\AskTools::run('hub_list', ['module' => 'projects'], $u);
        $this->assertCount(1, $narrow['rows'], 'الجوابُ يطابق الشركةَ المعروضة في التطبيق');
        $this->assertStringNotContainsString('QWXZ-OTHER-CO', json_encode($narrow, JSON_UNESCAPED_UNICODE));
    }

    public function test_السؤالُ_والمتابعةُ_والخيوطُ_لصاحبها(): void
    {
        $u = $this->asker();
        $this->ready();
        $h = $this->auth($u);

        $this->bindAnswer('لديك مشروعٌ واحد QWXZ-MOB');
        $r = $this->postJson('/api/mobile/v1/ask', ['q' => 'ما مشاريعي؟'], $h)->assertOk();
        $this->assertTrue($r->json('data.ok'));
        $this->assertStringContainsString('QWXZ-MOB', $r->json('data.answer'));
        $this->assertSame('projects', $r->json('data.sources.0.module'));
        $thread = $r->json('data.thread');
        $this->assertNotNull($thread);

        // لا مظروفَ ولا حمولةَ أداةٍ ولا مفتاحَ ملاحظة
        $keys = $this->allKeysDeep($r->json());
        foreach (['envelope', 'fence', 'refs', 'findings', 'scope', 'fields'] as $k) {
            $this->assertNotContains($k, $keys, "مفتاحٌ داخليٌّ «{$k}» في حمولة الجوال");
        }

        $gen = $this->bindAnswer('جوابُ المتابعة');
        $this->postJson('/api/mobile/v1/ask', ['q' => 'وكم عددها؟', 'thread' => $thread], $h)->assertOk()
            ->assertJsonPath('data.thread', $thread);
        $this->assertStringContainsString('ما مشاريعي؟', $gen->askedWith, 'المتابعةُ تحمل السؤالَ السابق');
        $this->assertStringNotContainsString('QWXZ-MOB', $gen->askedWith, 'لا الجوابَ السابق');

        $this->getJson('/api/mobile/v1/ask/threads', $h)->assertOk()->assertJsonPath('data.threads.0.id', $thread);
        $turns = $this->getJson("/api/mobile/v1/ask/threads/{$thread}", $h)->assertOk()->json('data.turns');
        $this->assertCount(2, $turns);
        $this->assertFalse($turns[0]['hidden']);
    }

    public function test_خيطُ_غيري_٤٠٤_قراءةً_وسؤالاً_ومحواً(): void
    {
        $alice = $this->asker();
        $bob = $this->asker();
        $t = AskMemory::record($alice, null, 'سؤالُ أليس', ['ok' => true, 'answer' => 'سرّ', 'sources' => []]);
        $this->ready();
        $h = $this->auth($bob);

        $this->getJson("/api/mobile/v1/ask/threads/{$t->id}", $h)->assertNotFound();
        $this->deleteJson("/api/mobile/v1/ask/threads/{$t->id}", [], $h)->assertNotFound();
        $this->bindAnswer('x');
        $this->postJson('/api/mobile/v1/ask', ['q' => 'تسلّل', 'thread' => $t->id], $h)->assertNotFound();
        $this->deleteJson('/api/mobile/v1/ask/threads', [], $h)->assertOk()->assertJsonPath('data.deleted', 0);
        $this->assertNotNull(AskThread::find($t->id), 'محوُ الكلِّ عند غيرِه لا يمسّ خيطَها');
        $this->getJson('/api/mobile/v1/ask/threads', $h)->assertOk()->assertJsonPath('data.threads', []);
    }

    public function test_بلا_رايةٍ_٤٠٣_وحسابُ_العميل_محجوبٌ_بالسياج(): void
    {
        $this->ready();
        $plain = $this->asker(false);
        $this->postJson('/api/mobile/v1/ask', ['q' => 'سؤال'], $this->auth($plain))->assertForbidden();
        $this->getJson('/api/mobile/v1/ask/threads', $this->auth($plain))->assertForbidden();

        $client = $this->asker(true, ['account_type' => 'client']);
        // السياجُ يردّ ما خارج قائمة العميل البيضاء ٤٠٤ — لا يكشف حتى وجودَ المسار (MobilePortalGuard)
        $this->postJson('/api/mobile/v1/ask', ['q' => 'سؤال'], $this->auth($client))->assertNotFound();
        $this->getJson('/api/mobile/v1/ask/threads', $this->auth($client))->assertNotFound();
    }

    public function test_الجوابُ_المحفوظُ_يُخفى_على_الجوال_حين_يضيق_النطاق(): void
    {
        $u = $this->asker();
        $other = Company::create(['name_ar' => 'أخرى']);
        $p = Project::query()->where('company_id', $this->company->id)->firstOrFail();
        $t = AskMemory::record($u, null, 'حالُ المشروع؟', ['ok' => true, 'answer' => 'QWXZ-STATE',
            'sources' => [['module' => 'projects', 'ids' => [$p->id], 'refs' => []]]]);
        $u->forceFill(['companies' => [$other->id]])->save();

        $turn = $this->getJson("/api/mobile/v1/ask/threads/{$t->id}", $this->auth($u->fresh()))->assertOk()->json('data.turns.0');
        $this->assertTrue($turn['hidden']);
        $this->assertNull($turn['answer']);
    }

    public function test_المسارُ_موثَّقٌ_في_المواصفة_ومصنَّفٌ_في_بيان_القدرات(): void
    {
        $spec = $this->getJson('/api/mobile/v1/openapi.json')->assertOk()->json();
        $this->assertArrayHasKey('/api/mobile/v1/ask', $spec['paths']);
        $this->assertArrayHasKey('/api/mobile/v1/ask/threads/{id}', $spec['paths']);
        $caps = \App\Support\Mobile\MobileOpenApi::capabilities();
        // (خطّة التطبيق 4.7) + `ask/stream` — البثُّ بجوار السؤال لا بديلاً عنه
        // و`ask/voice` (F-025) قراءةً وإرسالاً
        $this->assertSame(8, $caps['areas']['ask']['count']);
        $this->assertSame(['get', 'post'], array_keys($spec['paths']['/api/mobile/v1/ask/voice']));
        $this->assertArrayHasKey('/api/mobile/v1/ask/stream', $spec['paths']);
    }

    public function test_علمُ_can_ask_في_الإقلاع_يتبع_الصلاحيّةَ_والبوّابة(): void
    {
        $u = $this->asker();
        $this->assertFalse($this->getJson('/api/mobile/v1/bootstrap', $this->auth($u))->assertOk()->json('data.feature_flags.can_ask'),
            'بوّابةٌ غيرُ جاهزة ⇒ لا مدخل');
        $this->ready();
        $this->assertTrue($this->getJson('/api/mobile/v1/bootstrap', $this->auth($u))->assertOk()->json('data.feature_flags.can_ask'));
        $noFlag = $this->asker(false);
        $this->assertFalse($this->getJson('/api/mobile/v1/bootstrap', $this->auth($noFlag))->assertOk()->json('data.feature_flags.can_ask'));
    }

    /* ══════════ ملفٌّ مع السؤال (C-026) ══════════ */

    private function attached(string $text = 'البند الرابع: غرامةُ التأخير QWXZ-CLAUSE عن كلِّ أسبوع.', string $name = 'QWXZ-NAME.txt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $text);
    }

    public function test_ملفٌّ_مع_السؤال_يُقرأ_ويبقى_مع_محادثته(): void
    {
        $this->ready();
        $h = $this->auth($this->asker());
        $limits = $this->getJson('/api/mobile/v1/ask/threads', $h)->assertOk()->json('data.file_limits');
        $this->assertSame([AskFile::TYPES, AskFile::maxKb(), AskFile::MAX_PAGES], [$limits['types'], $limits['max_kb'], $limits['max_pages']]);

        $gen = $this->answersAtOnce('في البند الرابع غرامة [#1].');
        $r = $this->post('/api/mobile/v1/ask', ['file' => $this->attached()], $h + ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.question', AskFile::QUESTION)->assertJsonPath('data.sources.0.label', 'الملف المرفق')->assertJsonPath('data.sources.0.module', null);
        $this->assertSame(['QWXZ-NAME.txt', 'جزء واحد', null, []], array_map(fn ($k) => $r->json('data.file')[$k], ['name', 'size', 'pages', 'unread_pages']));
        $this->assertStringContainsString('QWXZ-CLAUSE', $gen->everythingSeen());
        $this->assertStringNotContainsString('QWXZ-CLAUSE', (string) $r->getContent(), 'نصُّ الملفِّ لا يُعاد إلى الجهاز');

        $thread = $r->json('data.thread');
        $this->assertStringNotContainsString('QWXZ', (string) $this->getJson('/api/mobile/v1/ask/threads', $h)->assertOk()->getContent());
        $this->getJson("/api/mobile/v1/ask/threads/{$thread}", $h)->assertOk()->assertJsonPath('data.file.name', 'QWXZ-NAME.txt');

        // المتابعةُ JSON عاديّ، والبثُّ يقول إنّه يقرأ الملفَّ الجديد
        $gen = $this->answersAtOnce('نعم [#1].');
        $this->postJson('/api/mobile/v1/ask', ['q' => 'ومتى تُحسب؟', 'thread' => $thread], $h)->assertOk()->assertJsonPath('data.file.name', 'QWXZ-NAME.txt');
        $this->assertStringContainsString('QWXZ-CLAUSE', $gen->everythingSeen());
        $gen = $this->answersAtOnce('ملفٌّ آخر [#1].');
        $events = $this->sse($this->post('/api/mobile/v1/ask/stream', ['q' => 'وهذا؟', 'thread' => $thread, 'file' => $this->attached('نصٌّ ثانٍ QWXZ-SECOND', 'second.md')], $h)->assertOk());
        $this->assertSame(['file', 'think', 'read'], array_values(array_unique([...array_intersect(['file', 'think', 'read'], array_column(array_column($events, 'data'), 'stage'))])));
        $this->assertSame('second.md', end($events)['data']['data']['file']['name']);
        $this->assertStringContainsString('QWXZ-SECOND', $gen->everythingSeen());

        $this->postJson('/api/mobile/v1/ask', ['q' => 'ما في الملف؟', 'thread' => $thread], $this->auth($this->asker()))->assertNotFound();
    }

    /** ما لا يُقرأ إخفاقٌ برمزِه ورسالتِه، لا خطأُ تحقّق: السؤالُ وصل والملفُّ لم يُقرأ */
    public function test_ملفٌّ_لا_يُقرأ_يعود_برمزِه(): void
    {
        $this->ready();
        $h = $this->auth($this->asker()) + ['Accept' => 'application/json'];
        $gen = $this->answersAtOnce('لا يُنادى');
        foreach (['FILE_KIND' => $this->attached('x', 'photo.png'), 'FILE_NO_TEXT' => $this->attached(' '), 'FILE_TOO_BIG' => new UploadedFile(__FILE__, 'big.pdf', null, UPLOAD_ERR_INI_SIZE, true)] as $code => $file) {
            $this->post('/api/mobile/v1/ask', ['q' => 'ما فيه؟', 'file' => $file], $h)->assertOk()->assertJsonPath('data.ok', false)
                ->assertJsonPath('data.failure', $code)->assertJsonPath('data.message', AskFailures::message($code))->assertJsonPath('data.file', null);
        }
        $this->assertSame([], $gen->seenEnvelopes);
        $this->postJson('/api/mobile/v1/ask', ['q' => 'ما فيه؟', 'file' => 'نصّ'], $h)->assertStatus(422);
        $this->postJson('/api/mobile/v1/ask', [], $h)->assertStatus(422);
    }

    public function test_المواصفةُ_تصف_السؤالَ_بملفٍّ_وبلا_ملفّ(): void
    {
        $spec = $this->getJson('/api/mobile/v1/openapi.json')->assertOk()->json();
        foreach (['ask', 'ask/stream'] as $path) {
            $body = $spec['paths']["/api/mobile/v1/{$path}"]['post']['requestBody']['content'];
            $this->assertSame('#/components/schemas/AskQuestion', $body['application/json']['schema']['$ref']);
            $this->assertSame('#/components/schemas/AskQuestionWithFile', $body['multipart/form-data']['schema']['$ref']);
        }
        $with = $spec['components']['schemas']['AskQuestionWithFile'];
        $this->assertSame('binary', $with['allOf'][1]['properties']['file']['format']);
        foreach (['FILE_KIND', 'FILE_TOO_BIG', 'FILE_TOO_LONG', 'FILE_NO_TEXT', 'FILE_LOCKED', 'FILE_UNREADABLE'] as $code) $this->assertStringContainsString($code, $with['description']);
    }

    /* ══════════ «اسأل عن هذا السجل» (C-025 · F-024) ══════════ */

    /** يجيب من أوّلِ خطوة: السجلُّ قرأه الخادمُ قبلها */
    private function answersAtOnce(string $text): ScriptedGenerator
    {
        $gen = new ScriptedGenerator([['kind' => 'answer', 'answer' => $text, 'sources' => [1]]]);
        $this->app->instance(AskGenerator::class, $gen);

        return $gen;
    }

    public function test_سؤالٌ_عن_سجلٍّ_بوحدته_ومعرّفه_والمحادثةُ_تبقى_عنه(): void
    {
        $u = $this->asker();
        $this->ready();
        $h = $this->auth($u);
        $p = Project::query()->where('company_id', $this->company->id)->sole();

        $gen = $this->answersAtOnce('حالُه جيّدٌ [#1].');
        $r = $this->postJson('/api/mobile/v1/ask', ['module' => 'projects', 'id' => $p->id, 'title' => 'QWXZ-FORGED'], $h)->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.about.module', 'projects')->assertJsonPath('data.about.id', $p->id)
            ->assertJsonPath('data.about.title', 'مشروعُ الجوال')->assertJsonPath('data.about.available', true);
        $this->assertStringContainsString('لخّص حالَ هذا المشروع', $r->json('data.question'), 'السؤالُ الذي صاغه الخادمُ يعرضه التطبيق');
        $this->assertStringContainsString('مشروعُ الجوال', $gen->everythingSeen());
        $this->assertStringNotContainsString('QWXZ-FORGED', $gen->everythingSeen() . $gen->askedWith);
        foreach (['envelope', 'fence', 'refs', 'findings', 'scope', 'fields'] as $k) $this->assertNotContains($k, $this->allKeysDeep($r->json()));

        $thread = $r->json('data.thread');
        $this->getJson('/api/mobile/v1/ask/threads', $h)->assertOk()->assertJsonPath('data.threads.0.about.title', 'مشروعُ الجوال');
        $this->getJson("/api/mobile/v1/ask/threads/{$thread}", $h)->assertOk()->assertJsonPath('data.about.id', $p->id);

        $p->update(['name' => 'مشروعُ الجوال بعد التعديل']);
        $gen = $this->answersAtOnce('نعم [#1].');
        $done = $this->sse($this->postJson('/api/mobile/v1/ask/stream', ['q' => 'وهل تأخّر؟', 'thread' => $thread], $h)->assertOk());
        $this->assertSame('done', end($done)['event']);
        $this->assertSame('مشروعُ الجوال بعد التعديل', end($done)['data']['data']['about']['title']);
        $this->assertStringContainsString('مشروعُ الجوال بعد التعديل', $gen->everythingSeen(), 'المتابعةُ تقرأ السجلَّ من جديد');
    }

    public function test_سجلٌّ_ليس_له_٤٠٤_قبل_البثّ_وبعد_اختيارِ_شركةٍ_أخرى(): void
    {
        $other = Company::create(['name_ar' => 'شركةٌ أخرى']);
        $theirs = Project::create(['name' => 'QWXZ-THEIRS', 'company_id' => $other->id]);
        $mine = Project::query()->where('company_id', $this->company->id)->sole();
        $u = $this->asker();
        $this->ready();
        $h = $this->auth($u);
        $gen = $this->answersAtOnce('x');

        foreach (['/api/mobile/v1/ask', '/api/mobile/v1/ask/stream'] as $url) {
            foreach ([$theirs->id, (string) Str::uuid()] as $id) {
                $r = $this->postJson($url, ['module' => 'projects', 'id' => $id], $h)->assertNotFound()->assertJsonPath('code', 'RESOURCE_NOT_FOUND');
                $this->assertStringNotContainsString('QWXZ-THEIRS', (string) $r->getContent());
            }
            $this->postJson($url, ['module' => 'projects'], $h)->assertStatus(422);
            $this->postJson($url, ['id' => $mine->id, 'q' => 'ما هذا؟'], $h)->assertStatus(422);
            $this->postJson($url, ['module' => 'projects', 'id' => ['x']], $h)->assertStatus(422);
        }
        // عدسةُ الشركة: ما خرج منها لا يُسأل عنه
        $u->forceFill(['companies' => [$this->company->id, $other->id]])->save();
        $this->postJson('/api/mobile/v1/ask', ['module' => 'projects', 'id' => $mine->id], $h + ['X-Lynomia-Company' => $other->id])->assertNotFound();
        $this->assertSame([], $gen->seenEnvelopes);
        $this->assertSame(0, AskThread::query()->count());
    }

    /* ══════════ «ماذا ينتظرني؟» بلا نموذج (C-061) ══════════ */

    public function test_ماذا_ينتظرني_يُجاب_على_الجوال_والذكاءُ_مطفأ(): void
    {
        $u = $this->asker();
        $h = $this->auth($u);
        $p = Project::query()->where('company_id', $this->company->id)->sole();
        $t = \App\Models\Task::create(['title' => 'مهمّتي QWXZ-TASK', 'due' => today()->toDateString(), 'assignee_id' => $u->id, 'project_id' => $p->id, 'company_id' => $this->company->id, 'status' => 'جديدة']);

        $flags = $this->getJson('/api/mobile/v1/bootstrap', $h)->assertOk()->json('data.feature_flags');
        $this->assertSame([false, true], [$flags['can_ask'], $flags['can_ask_waiting']], 'التطبيقُ يعرض زرَّه وحدَه حين يُطفأ المساعد');
        $this->assertFalse($this->getJson('/api/mobile/v1/bootstrap', $this->auth($this->asker(false)))->assertOk()->json('data.feature_flags.can_ask_waiting'));

        $r = $this->postJson('/api/mobile/v1/ask', ['q' => 'ماذا ينتظرني؟'], $h)->assertOk()->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.waiting.items.0.title', 'مهمّتي QWXZ-TASK')->assertJsonPath('data.waiting.items.0.target.module', 'tasks')
            ->assertJsonPath('data.waiting.items.0.target.id', $t->id)->assertJsonPath('data.waiting.items.0.when', 'الموعدُ اليوم')->assertJsonPath('data.waiting.more', 0);
        $this->assertStringContainsString('QWXZ-TASK', $r->json('data.answer'), 'ومن لا يعرف `waiting` يعرض النصَّ كاملاً');
        $this->assertStringNotContainsString('http', json_encode($r->json('data.waiting'), JSON_UNESCAPED_SLASHES), 'لا رابطَ ويبٍ يخرج إلى الجوال');
        $done = $this->sse($this->postJson('/api/mobile/v1/ask/stream', ['q' => 'ما مهامي؟'], $h)->assertOk());
        $this->assertSame('مهمّتي QWXZ-TASK', end($done)['data']['data']['waiting']['items'][0]['title']);
        $this->assertNull($this->postJson('/api/mobile/v1/ask', ['q' => 'ما مشاريعي؟'], $h)->assertOk()->json('data.waiting'));
    }

    /** الشركةُ المختارة في التطبيق تضيّق ما يُسرد، وما خرج منها يُقال عددُه */
    public function test_ماذا_ينتظرني_داخل_الشركة_المختارة(): void
    {
        $u = $this->asker();
        $other = Company::create(['name_ar' => 'شركةٌ ثانية له']);
        $u->update(['companies' => [$this->company->id, $other->id]]);
        foreach ([[$this->company, 'مهمّةُ الأولى QWXZ-ONE'], [$other, 'مهمّةُ الثانية QWXZ-TWO']] as [$c, $title]) {
            $p = Project::create(['name' => 'مشروع ' . $title, 'company_id' => $c->id]);
            \App\Models\Task::create(['title' => $title, 'due' => today()->toDateString(), 'assignee_id' => $u->id, 'project_id' => $p->id, 'company_id' => $c->id, 'status' => 'جديدة']);
        }
        $h = $this->auth($u);
        $all = $this->postJson('/api/mobile/v1/ask', ['q' => 'ماذا ينتظرني؟'], $h)->assertOk();
        $this->assertStringContainsString('أمران', $all->json('data.answer'));

        $one = $this->postJson('/api/mobile/v1/ask', ['q' => 'ماذا ينتظرني؟'], $h + ['X-Lynomia-Company' => $this->company->id])->assertOk();
        $this->assertCount(1, $one->json('data.waiting.items'));
        $this->assertStringContainsString('QWXZ-ONE', $one->json('data.answer'));
        $this->assertStringNotContainsString('QWXZ-TWO', $one->json('data.answer'));
        $this->assertStringContainsString('وغيرُه أمر واحد خارجَ الشركة أو العميل المختار', $one->json('data.answer'));
    }

    /* ══════════ 4.7 — «اسأل Hub» بالبثّ (SSE) ══════════ */

    /**
     * أحداثُ البثّ مقروءةً — `sendContent` داخل مخزنَين متداخلَين: البثُّ يدفع (`ob_flush`)
     * مخزنَه الداخليَّ إلى الخارجيّ فلا يضيع منه شيءٌ في الالتقاط.
     *
     * @return list<array{event:string, data:array}>
     */
    private function sse(\Illuminate\Testing\TestResponse $res): array
    {
        ob_start();
        ob_start();
        $res->baseResponse->sendContent();
        $inner = (string) ob_get_clean();
        $raw = (string) ob_get_clean() . $inner;

        $out = [];
        foreach (preg_split("/\n\n/", trim($raw)) as $block) {
            if (! preg_match('/^event: (\S+)\ndata: (.*)$/s', trim($block), $m)) continue;
            $out[] = ['event' => $m[1], 'data' => json_decode($m[2], true)];
        }

        return $out;
    }

    public function test_البثُّ_يرسل_تقدّماً_ثمّ_حمولةَ_السؤال_نفسَها(): void
    {
        $u = $this->asker();
        $this->ready();
        $h = $this->auth($u);
        $this->bindAnswer('لديك مشروعٌ واحد QWXZ-SSE');

        $res = $this->postJson('/api/mobile/v1/ask/stream', ['q' => 'ما مشاريعي؟'], $h)->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $res->headers->get('Content-Type'));
        $events = $this->sse($res);
        $names = array_column($events, 'event');

        $this->assertContains('progress', $names);
        $this->assertSame('done', end($names), 'آخرُ حدثٍ done');
        $this->assertNotContains('error', $names);
        foreach ($events as $e) {
            if ($e['event'] === 'progress') {
                $this->assertContains($e['data']['stage'], ['think', 'read']);
                $this->assertNotSame('', $e['data']['text']);
            }
        }
        $read = collect($events)->firstWhere('data.stage', 'read');
        $this->assertNotNull($read, 'حدثُ القراءة يُبثّ باسم الوحدة');

        $done = end($events)['data'];
        $this->assertTrue($done['data']['ok']);
        $this->assertStringContainsString('QWXZ-SSE', $done['data']['answer']);
        $this->assertSame('projects', $done['data']['sources'][0]['module']);
        $this->assertNotNull($done['data']['thread'], 'الخيطُ يُحفظ كما في POST ask');
        $this->assertArrayHasKey('request_id', $done);
        $keys = $this->allKeysDeep($done);
        foreach (['envelope', 'fence', 'refs', 'findings'] as $k) {
            $this->assertNotContains($k, $keys, "مفتاحٌ داخليٌّ «{$k}» في حدث done");
        }
    }

    public function test_البثُّ_يرفض_قبل_فتحه_بردٍّ_JSON_عاديّ(): void
    {
        $this->ready();
        $alice = $this->asker();
        $t = AskMemory::record($alice, null, 'سؤالُ أليس', ['ok' => true, 'answer' => 'سرّ', 'sources' => []]);
        $bob = $this->asker();
        $hb = $this->auth($bob);

        // خيطُ غيري ⇒ ٤٠٤ JSON قبل أيّ رأس 200
        $this->postJson('/api/mobile/v1/ask/stream', ['q' => 'تسلّل', 'thread' => $t->id], $hb)
            ->assertNotFound()->assertJsonPath('code', 'RESOURCE_NOT_FOUND');
        // تحقّقٌ فاشل ⇒ ٤٢٢
        $this->postJson('/api/mobile/v1/ask/stream', [], $hb)->assertStatus(422);
        // بلا راية ⇒ ٤٠٣، والعميلُ محجوبٌ بالسياج ⇒ ٤٠٤
        $this->postJson('/api/mobile/v1/ask/stream', ['q' => 'سؤال'], $this->auth($this->asker(false)))->assertForbidden();
        $this->postJson('/api/mobile/v1/ask/stream', ['q' => 'سؤال'],
            $this->auth($this->asker(true, ['account_type' => 'client'])))->assertNotFound();
    }
}
