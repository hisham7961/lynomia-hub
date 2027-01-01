<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiPolicyRule;
use App\Models\AskThread;
use App\Models\AskTurn;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskSubject;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Governance\AiPolicy;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * **«اسأل عن هذا السجل»** (C-025 · F-024): العميلُ يرسل الوحدةَ والمعرّفَ، والخادمُ يفحص ويقرأ ويصوغ. ما ليس له ٤٠٤،
 * وما حُجب عنه لا يصل النموذج، والمحادثةُ تبقى عن السجلِّ ما بقي له.
 */
class AskSubjectTest extends AskReadyCase
{
    private Contract $mine;

    private Contract $theirs;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::create(['name' => 'عميلُ ألِف QWXZ-CLIENT', 'company_id' => $this->alpha->id]);
        $this->mine = Contract::create(['title' => 'عقدُ الصيانة QWXZ-MINE', 'type' => 'عقد صيانة', 'company_id' => $this->alpha->id, 'client_id' => $this->client->id, 'party' => 'QWXZ-PARTY',
            'value' => 48210, 'currency' => 'د.ك', 'date_start' => '2026-02-01', 'date_end' => '2027-01-31', 'status' => 'ساري', 'notes' => 'غرامةُ التأخير QWXZ-NOTES']);
        $this->theirs = Contract::create(['title' => 'عقدُ غيرِه QWXZ-THEIRS', 'type' => 'عقد عميل', 'company_id' => $this->beta->id, 'value' => 999111, 'status' => 'ساري']);
    }

    /** مولِّدٌ يجيب من أوّلِ خطوة */
    private function says(string $text = 'العقدُ ساري [#1].', array $sources = [1]): ScriptedGenerator
    {
        $gen = new ScriptedGenerator([['kind' => 'answer', 'answer' => $text, 'sources' => $sources]]);
        $this->app->instance(AskGenerator::class, $gen);

        return $gen;
    }

    /** @return array<string, mixed> صفُّ السجلِّ كما رآه النموذج */
    private function seen(ScriptedGenerator $gen, int $step = 0): array
    {
        return $this->payload($gen, $step)['data'][0]['rows'][0];
    }

    private function payload(ScriptedGenerator $gen, int $step = 0): array
    {
        return json_decode(implode("\n", array_slice(explode("\n", $gen->seenEnvelopes[$step]['envelope']), 1, -1)), true, 512, JSON_THROW_ON_ERROR);
    }

    private function about(Contract $c): array
    {
        return ['module' => 'contracts', 'id' => (string) $c->id];
    }

    public function test_فتحُ_الصفحة_عن_السجل_لا_يسأل_ولا_يحفظ(): void
    {
        $gen = $this->says();
        $this->actingAs($this->asker)->get(route('ask.index', $this->about($this->mine)))->assertOk()
            ->assertSee('لخّص هذا العقد')->assertSee('عقدُ الصيانة QWXZ-MINE');

        $this->assertSame([], $gen->seenEnvelopes);
        $this->assertSame(0, AskThread::query()->count());
    }

    public function test_لخّص_هذا_من_صفحةِ_عقدٍ_يقرأ_العقدَ_نفسَه_كاملاً(): void
    {
        $gen = $this->says('عقدُ صيانةٍ ينتهي 2027-01-31 [#1].');
        // ما يرسله العميلُ فوق الوحدةِ والمعرّف لا يُقرأ
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine) + ['title' => 'QWXZ-FORGED', 'label' => 'QWXZ-FORGED'])
            ->assertOk()->assertSee('عقدُ صيانةٍ ينتهي 2027-01-31');

        $row = $this->seen($gen);
        foreach (['title' => 'عقدُ الصيانة QWXZ-MINE', 'currency' => 'د.ك', 'start' => '2026-02-01', 'end' => '2027-01-31', 'status' => 'ساري', 'notes' => 'غرامةُ التأخير QWXZ-NOTES', 'clientId' => 'عميلُ ألِف QWXZ-CLIENT'] as $k => $v) {
            $this->assertSame($v, $row[$k] ?? null, "الحقلُ [$k] لم يصل كما هو: العقدُ قُرئ ناقصاً");
        }
        $this->assertStringContainsString('48210', (string) $row['value']);
        $about = $this->payload($gen)['trusted']['about'];
        $this->assertSame(['contracts', (string) $this->mine->id, 1], [$about['module'], $about['id'], $about['source']]);
        $this->assertContains('الارتباط', $about['empty_fields'], 'الحقلُ الخالي يُسمّى خالياً');
        $this->assertNotContains('العميل', $about['empty_fields']);
        $this->assertStringContainsString('هذا العقد', $gen->askedWith);
        $this->assertStringContainsString((new \ReflectionClass(AskSubject::class))->getConstant('ASK')['contracts'][1], $gen->askedWith, 'السؤالُ يصوغه الخادم');
        $this->assertStringNotContainsString('QWXZ-FORGED', $gen->everythingSeen() . $gen->askedWith);

        $t = AskThread::query()->sole();
        $this->assertSame(['contracts', (string) $this->mine->id], [$t->about_module, $t->about_id]);
        $this->assertStringNotContainsString('QWXZ', (string) $t->title . AskTurn::query()->sole()->question, 'اسمُ السجلِّ لا يُحفظ: يُقرأ عند العرض');
    }

    public function test_وسؤالُ_المتابعةِ_يبقى_عنه_والمحادثةُ_وحدَها_تُرسَل(): void
    {
        $this->says();
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk();
        $t = AskThread::query()->sole();

        // تغيّر السجلُّ بينهما: المتابعةُ تقرأ ما هو عليه الآن
        $this->mine->update(['status' => 'منتهي']);
        $gen = $this->says('انتهى [#1].');
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'وما حالُه الآن؟', 'thread' => $t->id])->assertOk()
            ->assertSee('عقدُ الصيانة QWXZ-MINE');
        $this->assertSame('منتهي', $this->seen($gen)['status']);
        $this->assertStringContainsString('وما حالُه الآن؟', $gen->askedWith);
        $this->assertSame(1, AskThread::query()->count());
        $this->assertSame(2, AskTurn::query()->where('thread_id', $t->id)->count());

        // وسجلٌّ آخرُ محادثةٌ أخرى، ولو أُرسلت معه المحادثةُ الأولى
        $other = Contract::create(['title' => 'عقدٌ ثانٍ', 'type' => 'عقد عميل', 'company_id' => $this->alpha->id, 'status' => 'مسودة']);
        $gen = $this->says('مسودةٌ [#1].');
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($other) + ['thread' => $t->id, 'q' => 'وهذا؟'])->assertOk();
        $this->assertSame('عقدٌ ثانٍ', $this->seen($gen)['title']);
        $this->assertSame(2, AskThread::query()->count());
        $this->assertStringNotContainsString('وما حالُه الآن؟', $gen->askedWith, 'أسئلةُ محادثةٍ عن سجلٍّ آخرَ لا تُحمل');
    }

    /** غيرُ الموجودِ وسجلُّ شركةٍ أخرى ووحدةٌ ليست له: ردٌّ واحد، ولا نداءَ ولا محادثة */
    public function test_ما_ليس_له_٤٠٤_في_كلِّ_باب(): void
    {
        $noContracts = $this->scopedUser('nocontracts@ask.local', [$this->alpha->id], ['projects', 'clients']);
        $gen = $this->says();
        $cases = [
            'شركةٌ أخرى' => [$this->asker, $this->about($this->theirs)],
            'لا وجودَ له' => [$this->asker, ['module' => 'contracts', 'id' => (string) Str::uuid()]],
            'وحدةٌ لا وجودَ لها' => [$this->asker, ['module' => 'nothing', 'id' => (string) $this->mine->id]],
            'وحدةٌ ليست له' => [$noContracts, $this->about($this->mine)],
            'بلا معرّف' => [$this->asker, ['module' => 'contracts']],
            'بلا وحدة' => [$this->asker, ['id' => (string) $this->mine->id]],
            'معرّفٌ مصفوفة' => [$this->asker, ['module' => 'contracts', 'id' => ['x']]],
        ];
        foreach ($cases as $why => [$u, $in]) {
            $this->actingAs($u)->get(route('ask.index', $in))->assertNotFound();
            $this->actingAs($u)->post(route('ask.run'), $in)->assertNotFound();
            $this->actingAs($u)->post(route('ask.stream'), $in + ['q' => 'ما قيمتُه؟'])->assertNotFound();
        }
        $this->assertSame([], $gen->seenEnvelopes);
        $this->assertSame(0, AskThread::query()->count());
    }

    public function test_والمحذوفُ_٤٠٤_ولا_زرَّ_في_صفحته(): void
    {
        $this->mine->delete();
        $this->actingAs($this->asker)->get(route('ask.index', $this->about($this->mine)))->assertNotFound();
        $this->actingAs($this->asker)->get(route('m.show', ['contracts', $this->mine->id]))->assertOk()->assertDontSee('data-ask-about', false);
    }

    /** حقلٌ حُجب عن الدور لا تصل قيمتُه، ولا يُسمّى خالياً فيُفهم أنّ له قيمة */
    public function test_الحقلُ_المحجوبُ_لا_يصل_ولا_يُذكر(): void
    {
        $this->asker->role->update(['field_rules' => ['contracts' => ['value' => 'hide', 'notes' => 'hide']]]);
        $gen = $this->says();
        $this->actingAs($this->asker->fresh())->post(route('ask.run'), $this->about($this->mine))->assertOk();

        $all = $gen->everythingSeen();
        $this->assertStringNotContainsString('48210', $all);
        $this->assertStringNotContainsString('QWXZ-NOTES', $all);
        $about = $this->payload($gen)['trusted']['about'];
        $this->assertArrayNotHasKey('value', $about['field_labels']);
        $this->assertStringNotContainsString('القيمة', implode('|', $about['empty_fields']));
    }

    /** اسمُ العميل من وحدةٍ لا يراها السائلُ لا يبلغ النموذج؛ ومن يراها يبلغه، وجوابُه يُخفى إن سُحبت منه */
    public function test_اسمُ_المرجع_بصلاحيّةِ_وحدته_الآن_ولاحقاً(): void
    {
        $contractsOnly = $this->scopedUser('contractsonly@ask.local', [$this->alpha->id], ['contracts']);
        $gen = $this->says();
        $this->actingAs($contractsOnly)->post(route('ask.run'), $this->about($this->mine))->assertOk();
        $this->assertStringNotContainsString('QWXZ-CLIENT', $gen->everythingSeen());
        $this->assertSame('(مرجعٌ لا تراه)', $this->seen($gen)['clientId']);

        $this->says('الطرفُ عميلُ ألِف QWXZ-CLIENT [#1].');
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk();
        $t = AskThread::query()->where('user_id', $this->asker->id)->sole();
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $t->id]))->assertSee('الطرفُ عميلُ ألِف');

        $matrix = $this->asker->role->matrix;
        unset($matrix['clients']);
        $this->asker->role->update(['matrix' => $matrix]);
        $this->actingAs($this->asker->fresh())->get(route('ask.index', ['thread' => $t->id]))->assertOk()
            ->assertDontSee('الطرفُ عميلُ ألِف')->assertSee('أُخفي الجواب');
    }

    public function test_سُحب_منه_السجلُّ_فلا_يُكمل_السؤالَ_عنه_ولا_يُنادى_نموذج(): void
    {
        $this->says('قيمتُه 48210 [#1].');
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk();
        $t = AskThread::query()->sole();

        $this->asker->update(['companies' => [$this->beta->id]]);
        $gen = $this->says();
        $page = $this->actingAs($this->asker->fresh())->post(route('ask.run'), ['q' => 'وكم بقي؟', 'thread' => $t->id])->assertOk()
            ->assertSee(AskFailures::message(AskFailures::SUBJECT_GONE))->assertDontSee('QWXZ-MINE');
        $this->assertMaskedValueAbsent((string) $page->getContent(), '48210');
        $this->assertSame([], $gen->seenEnvelopes, 'سُئل النموذجُ عن سجلٍّ لم يعد لصاحبه');
        $this->assertSame(AskFailures::SUBJECT_GONE, AskTurn::query()->orderByDesc('id')->first()->failure);

        // والصفحةُ تقول ذلك ولا تعرض مربّعاً لا يُجيب
        $this->actingAs($this->asker->fresh())->get(route('ask.index', ['thread' => $t->id]))->assertOk()
            ->assertSee('ليس متاحاً لك الآن')->assertDontSee('id="askform"', false)->assertDontSee('QWXZ-MINE');
    }

    public function test_الزرُّ_في_صفحةِ_العقد_والمشروع_والعميل_ولا_يظهر_لمن_لا_يستطيع_السؤال(): void
    {
        $project = Project::query()->where('company_id', $this->alpha->id)->orderBy('id')->firstOrFail();
        $pages = [['contracts', $this->mine->id, 'اسأل عن هذا العقد'], ['projects', $project->id, 'اسأل عن هذا المشروع'], ['clients', $this->client->id, 'اسأل عن هذا العميل']];
        foreach ($pages as [$m, $id, $label]) {
            $this->actingAs($this->asker)->get(route('m.show', [$m, $id]))->assertOk()->assertSee($label)
                ->assertSee(e(route('ask.index', ['module' => $m, 'id' => $id])), false);
        }

        $mute = $this->scopedUser('mute@ask.local', [$this->alpha->id]);
        $mute->role->update(['flags' => []]);
        $this->actingAs($mute->fresh())->get(route('m.show', ['contracts', $this->mine->id]))->assertOk()->assertDontSee('data-ask-about', false);

        Settings::put('ai.enabled', '0', 'test');
        FeatureRegistry::flush();
        $this->actingAs($this->asker)->get(route('m.show', ['contracts', $this->mine->id]))->assertOk()->assertDontSee('data-ask-about', false);
    }

    /** نصٌّ أطولُ ممّا يسعه المظروفُ يُقصّ ويُسمّى، والجوابُ يُعلَن جزئيّاً، ويبقى متّسعٌ لما يُقرأ بعده */
    public function test_سجلٌّ_طويلٌ_يُقصّ_ويُقال(): void
    {
        $this->mine->update(['notes' => str_repeat('بندٌ طويل ', 900), 'obligations' => str_repeat('التزامٌ ', 900), 'alerts' => str_repeat('ا', 200)]);
        $gen = $this->says();
        $html = (string) $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk()->getContent();

        $about = $this->payload($gen)['trusted']['about'];
        $this->assertSame([], array_diff(['notes', 'obligations'], $about['cut_fields']));
        $this->assertSame('عقدُ الصيانة QWXZ-MINE', $this->seen($gen)['title'], 'القصيرُ لا يُقصّ لأجل الطويل');
        $this->assertLessThanOrEqual(AskSubject::ROOM + 200, mb_strlen(json_encode($this->seen($gen), JSON_UNESCAPED_UNICODE)));
        $this->assertStringContainsString('جوابٌ جزئيّ', $html);
    }

    /** يقرأ بعده ما يرتبط به: المظروفُ يسمّي الوحدةَ وحقلَ الإشارة، ممّا يراه وحدَه */
    public function test_ما_يشير_إليه_السجلُّ_يُعرف_ممّا_يراه_صاحبُه(): void
    {
        $project = Project::query()->where('company_id', $this->alpha->id)->orderBy('id')->firstOrFail();
        Task::create(['title' => 'مهمّةُ ألِف QWXZ-TASK', 'project_id' => $project->id, 'company_id' => $this->alpha->id, 'status' => 'جديدة']);
        $u = $this->scopedUser('projecttasks@ask.local', [$this->alpha->id], ['projects', 'tasks']);
        $gen = new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'tasks', 'filters' => [['field' => 'projectId', 'op' => 'eq', 'value' => (string) $project->id]]]],
            ['kind' => 'answer', 'answer' => 'مهمّتُه مهمّةُ ألِف [#2].', 'sources' => [2]],
        ]);
        $this->app->instance(AskGenerator::class, $gen);
        $this->actingAs($u)->post(route('ask.run'), ['module' => 'projects', 'id' => (string) $project->id])->assertOk()->assertSee('مهمّتُه مهمّةُ ألِف');

        $linked = $this->payload($gen)['trusted']['about']['linked_modules'];
        $this->assertSame('projectId', $linked['tasks']);
        $this->assertSame(['tasks'], array_keys($linked), 'وحدةٌ لا يراها تُذكر له');
        $this->assertStringContainsString('QWXZ-TASK', $gen->everythingSeen());
    }

    public function test_قراءةُ_السجل_لا_تُنقص_ما_للنموذج_من_قراءات(): void
    {
        Settings::put('ask.max_tool_calls', '1', 'test');
        $gen = new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_count', 'args' => ['module' => 'projects']],
            ['kind' => 'answer', 'answer' => 'لا شيء.', 'sources' => [1]],
        ]);
        $this->app->instance(AskGenerator::class, $gen);
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk();
        $this->assertTrue($gen->seenEnvelopes[1]['history'][1]['ok'], (string) ($gen->seenEnvelopes[1]['history'][1]['why'] ?? ''));
    }

    /** الجوابُ من السجلِّ المقروء لا يُعاد إلى النموذج بإلزامِ أداة: نداءٌ واحدٌ لا اثنان */
    public function test_المولّدُ_الحيُّ_يجيب_من_السجل_بنداءٍ_واحد(): void
    {
        Http::fake(['*' => Http::response(LiteLlmFixtures::answer('العقدُ ساري [#1].', LiteLlmFixtures::usage()), 200)]);
        $this->app->instance(AskGenerator::class, new LiteLlmAskGenerator());
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk()->assertSee('العقدُ ساري');
        Http::assertSentCount(1);
    }

    public function test_سياسةٌ_تمنع_الأدواتِ_تمنع_قراءةَ_السجلِّ_أيضاً(): void
    {
        AiPolicyRule::create(['key' => 'no-tools', 'label' => 'بلا أدوات', 'effect' => AiPolicy::ALLOW, 'scope_type' => 'global', 'allow_tools' => false, 'enabled' => true]);
        $gen = $this->says();
        $page = $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk()
            ->assertSee(AskFailures::message(AskFailures::POLICY_DENIED));
        $this->assertMaskedValueAbsent((string) $page->getContent(), '48210');
        $this->assertSame([], $gen->seenEnvelopes);
    }

    public function test_وبلا_ذاكرةٍ_يبقى_السجلُّ_في_الصفحة(): void
    {
        Settings::put('ask.memory', '0', 'test');
        $this->says();
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk()
            ->assertSee('name="id" value="' . $this->mine->id . '"', false)->assertSee('عقدُ الصيانة QWXZ-MINE');
    }

    /** محا المحادثةَ والجوابُ في الطريق: لا يُكتب دورٌ لا محادثةَ له */
    public function test_محادثةٌ_مُحيت_أثناء_الجواب_لا_تعود(): void
    {
        $this->says();
        $this->actingAs($this->asker)->post(route('ask.run'), $this->about($this->mine))->assertOk();
        $t = AskThread::query()->sole();
        $this->app->instance(AskGenerator::class, new ScriptedGenerator([['kind' => 'answer', 'answer' => 'جوابٌ متأخّر [#1].', 'sources' => [1]]],
            onStep: fn () => AskMemory::forget($this->asker, (string) $t->id)));
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'وبعد؟', 'thread' => $t->id])->assertOk()->assertSee('جوابٌ متأخّر');
        $this->assertSame([0, 0], [AskThread::query()->count(), AskTurn::query()->count()]);
    }

    public function test_وكلُّ_وحدةٍ_تُقرأ_سجلُّها_كاملاً_في_مظروفٍ_واحد(): void
    {
        $most = max(array_map(fn ($d) => count($d['fields'] ?? []), hub_modules()));
        $this->assertLessThanOrEqual(AskContext::MAX_FIELDS_WHOLE, $most + 1, 'وحدةٌ حقولُها أكثرُ ممّا يسعه السجلُّ الكامل');
        $this->assertLessThan(AskPolicy::MAX_CONTEXT_CHARS, AskSubject::ROOM + 1000);
    }
}
