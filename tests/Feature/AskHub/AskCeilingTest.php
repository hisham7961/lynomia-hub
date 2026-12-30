<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Models\Employee;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Privacy\Classification as C;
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
}
