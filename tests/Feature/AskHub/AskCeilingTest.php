<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\RecurringDoc;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Routing\AiProfiles;
use Illuminate\Support\Facades\Http;

/** (C-013) «اسأل Hub»: يقرأ السائلُ ما يملكه، ولا يخرج منه إلى مزوّدٍ إلا ما تحت سقفه */
class AskCeilingTest extends AskReadyCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Employee::create(['name' => 'موظف ألف', 'company_id' => $this->alpha->id, 'phone' => '0790001122', 'civil_id' => '99887766554']);
        // يقرأ الموظفين، ثم يجيب
        Http::fake(function ($req) {
            $this->sent[] = (array) json_decode((string) $req->body(), true);

            return Http::response(count(end($this->sent)['messages']) <= 3
                ? LiteLlmFixtures::toolCall([['name' => 'hub_list', 'args' => ['module' => 'hr']]])
                : LiteLlmFixtures::answer('في الشركة موظف واحد مسجّل [#1].', LiteLlmFixtures::usage()));
        });
    }

    private function ceiling(?string $level): void
    {
        AiProvider::query()->orderBy('id')->firstOrFail()->forceFill(['max_classification' => $level])->save();
    }

    private function ask(string $q = 'من يعمل في الشركة؟'): array
    {
        return AskPipeline::ask($q, $this->asker, new LiteLlmAskGenerator());
    }

    public function test_بلا_سقفٍ_يقرأ_المساعدُ_الموظفين_ويجيب_كما_كان(): void
    {
        $r = $this->ask();

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertStringContainsString('0790001122', (string) json_encode($this->sent[1]['messages'], JSON_UNESCAPED_UNICODE));
    }

    public function test_ما_قرأه_مقيدٌ_فلا_يبلغ_مزوّداً_سقفُه_سري(): void
    {
        $this->ceiling(C::CONFIDENTIAL);
        $r = $this->ask();

        $this->assertSame([false, AskFailures::ABOVE_CEILING], [$r['ok'], $r['failure']]);
        $this->assertCount(1, $this->sent, 'خرج السؤالُ وحدَه');
        $this->assertStringNotContainsString('0790001122', (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, AiUsageEvent::query()->count());
        $this->assertStringContainsString('كما هو', $r['message']);
    }

    public function test_وإن_كان_في_السلسلة_مزوّدٌ_يحملها_أكمل_عنده(): void
    {
        $this->ceiling(C::CONFIDENTIAL);
        $p = AiProvider::create(['catalog_key' => 'openai', 'label' => 'خادم الشركة', 'enabled' => true, 'credential_name' => 'hub-local-1', 'credential_state' => 'configured', 'is_local' => true]);
        $m = AiModel::query()->sole()->replicate(['id'])->forceFill(['provider_id' => $p->id, 'litellm_model_name' => 'local-chat', 'upstream_model' => 'fake/local', 'display_name' => 'محلي']);
        $m->save();
        AiProfiles::attach(AiProfile::query()->where('key', AskPolicy::PROFILE)->firstOrFail(), $m);

        $r = $this->ask();

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertSame(['fake-chat', 'local-chat'], array_column($this->sent, 'model'));
        $this->assertStringNotContainsString('0790001122', (string) json_encode($this->sent[0], JSON_UNESCAPED_UNICODE));
    }

    /** السؤالُ نصٌّ كتبه إنسانٌ وقد يسمّي أحداً: سريٌّ على الأقل */
    public function test_السؤالُ_نفسُه_لا_يخرج_إلى_مزوّدٍ_سقفُه_داخلي(): void
    {
        $this->ceiling(C::INTERNAL);
        $r = $this->ask('كم مشروعاً لدينا؟');

        $this->assertSame(AskFailures::ABOVE_CEILING, $r['failure']);
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageEvent::query()->count());

        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        $html = (string) $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كم مشروعاً لدينا؟'])->assertOk()->getContent();
        $this->assertStringContainsString(AskFailures::message(AskFailures::ABOVE_CEILING), $html);
        Http::assertNothingSent();
    }

    /** هاتفٌ في السؤال يرفعه إلى «مقيد»، ورقمُ فاتورةٍ أو مبلغٌ لا يرفعه */
    public function test_رقمُ_شخصٍ_في_السؤال_لا_يخرج_تحت_سقفٍ_سري(): void
    {
        $this->ceiling(C::CONFIDENTIAL);

        $this->assertSame(AskFailures::ABOVE_CEILING, $this->ask('لمن الرقم 0790001122؟')['failure']);
        Http::assertNothingSent();
        $this->ask('ما حالة الفاتورة 202600018822؟ ومن مشاريعنا ما ميزانيته فوق 12500000؟');
        $this->assertCount(1, $this->sent);
    }

    /**
     * «كم راتباً لسالم فوق ألفين؟» عددٌ يقول راتبَه، والصفرُ يقول إنه دونها. والدرجةُ ممّا رُشِّح به لا من العدد.
     *
     * @param list<array{0: string, 1: string, 2: string}> $filters
     */
    private function level(string $tool, string $module, array $filters, ?\App\Models\User $as = null): string
    {
        $r = AskTools::run($tool, ['module' => $module, 'filters' => array_map(fn (array $f) => array_combine(['field', 'op', 'value'], $f), $filters)], $as ?? $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);

        return Sensitivity::result($r);
    }

    public function test_عدٌّ_أو_قائمةٌ_رُشِّحت_براتبٍ_أو_إجازةٍ_درجتُها_درجةُ_ما_رُشِّح_به(): void
    {
        $row = fn (string $name, string $cat, int $amount, Company $co) => RecurringDoc::create(['name' => $name, 'kind' => 'مصروف', 'cat' => $cat, 'amount' => $amount, 'currency' => 'KWD', 'cycle' => 'شهري', 'next' => '2027-01-25', 'status' => 'مفعّل', 'company_id' => $co->id]);
        $row('راتب سالم المطيري', 'رواتب وأتعاب', 2375, $this->alpha);
        $row('استضافة الخوادم', 'استضافة وخدمات', 2375, $this->alpha);
        $row('راتب نورة الشمري', 'رواتب وأتعاب', 3100, $this->beta);
        FinDocument::create(['doc_no' => 'F-1', 'kind' => 'مصروف', 'cat' => 'رواتب وأتعاب', 'party' => 'سالم المطيري', 'total' => 2375, 'currency' => 'KWD', 'date' => '2026-12-01', 'company_id' => $this->alpha->id]);

        foreach ([
            // الراتبُ باسم صاحبه، ولو كان الجوابُ صفراً أو قائمةً فارغة
            ['hub_count', 'recur', [['name', 'contains', 'سالم'], ['amount', 'gt', '2000']], C::RESTRICTED],
            ['hub_count', 'recur', [['name', 'contains', 'سالم'], ['amount', 'gt', '999999']], C::RESTRICTED],
            ['hub_list', 'recur', [['name', 'contains', 'سالم'], ['amount', 'gt', '999999']], C::RESTRICTED],
            ['hub_count', 'recur', [['cat', 'eq', 'رواتب وأتعاب'], ['amount', 'gt', '2000']], C::RESTRICTED],
            ['hub_count', 'hr', [['salary', 'gt', '2000']], C::RESTRICTED, $this->owner],
            ['hub_count', 'leaves', [['type', 'eq', 'إجازة مرضية']], C::RESTRICTED],
            // ونظيرُه الذي ليس راتبَ أحد
            ['hub_count', 'recur', [['name', 'contains', 'استضافة'], ['amount', 'gt', '2000']], C::CONFIDENTIAL],
            ['hub_list', 'recur', [['name', 'contains', 'استضافة']], C::CONFIDENTIAL],
            ['hub_count', 'recur', [['amount', 'gt', '2000']], C::CONFIDENTIAL],
            ['hub_count', 'recur', [['status', 'eq', 'مفعّل']], C::INTERNAL],
            ['hub_count', 'recur', [], C::INTERNAL],
            ['hub_count', 'leaves', [], C::INTERNAL],
            // راتبٌ في شركةٍ لا يراها السائل: لا يقول الجوابُ عنه شيئاً، ولا يكشف الرفضُ أنه قائم
            ['hub_count', 'recur', [['name', 'contains', 'نورة'], ['amount', 'gt', '2000']], C::CONFIDENTIAL],
        ] as $case) {
            [$tool, $module, $filters, $want] = $case;
            $this->assertSame($want, $this->level($tool, $module, $filters, $case[4] ?? null), $tool . ' ' . $module . ' ' . json_encode($filters, JSON_UNESCAPED_UNICODE));
        }
        $both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
        $this->assertSame(C::RESTRICTED, $this->level('hub_count', 'recur', [['name', 'contains', 'نورة'], ['amount', 'gt', '2000']], $both));
    }

    /** الصفُّ راتبٌ ولو حُجب نوعُه عن السائل: تُسأل القاعدةُ لا الصفّ */
    public function test_صفُّ_راتبٍ_مقيدٌ_ولو_حُجب_نوعُه_عن_السائل(): void
    {
        RecurringDoc::create(['name' => 'سالم المطيري', 'kind' => 'مصروف', 'cat' => 'رواتب وأتعاب', 'amount' => 2375, 'currency' => 'KWD', 'cycle' => 'شهري', 'next' => '2027-01-25', 'status' => 'مفعّل', 'company_id' => $this->alpha->id]);
        $this->asker->role->forceFill(['field_rules' => ['recur' => ['cat' => 'hide']]])->save();
        $u = $this->asker->fresh();
        $r = AskTools::run('hub_list', ['module' => 'recur'], $u);

        $this->assertSame([1, false], [count($r['rows']), array_key_exists('cat', $r['rows'][0])], 'المشهد: الصفُّ يُرى ونوعُه لا');
        $this->assertSame(C::RESTRICTED, Sensitivity::result($r));
        $this->assertSame(C::RESTRICTED, $this->level('hub_count', 'recur', [['name', 'contains', 'سالم']], $u));
    }
}
