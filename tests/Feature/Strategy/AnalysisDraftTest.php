<?php

namespace Tests\Feature\Strategy;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\Issue;
use App\Models\Strategy\Plan;
use App\Models\Strategy\Point;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Insights\Strategy\AnalysisDraft;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\TestCase;

/** مسودةُ التحليل: من سجلّاتٍ يقرؤها الطالب، تُسقط ما لا يسنده سجل، ولا تدخل الخطةَ حتى يقبلها إنسان */
class AnalysisDraftTest extends TestCase
{
    use StrategyFixture;

    /** @var list<string> ما خرج من هنا إلى المزوّد */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $reply = ['points' => []];

    private Plan $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        foreach (['ai.enabled', 'ai.probe_ok', 'ai.generation_ok'] as $k) Settings::put($k, '1', 'test');
        Settings::put('ai.probe_fp', AiGateway::fingerprint(), 'test');
        Settings::put('ai.generation_fp', AiGateway::fingerprint(), 'test');
        FeatureRegistry::flush();
        AiProfiles::seed();
        $provider = AiProvider::create(['catalog_key' => 'openai', 'label' => 'مزوّد', 'enabled' => true, 'credential_name' => 'hub-st-' . substr(sha1((string) microtime(true)), 0, 10), 'credential_state' => 'configured']);
        AiProfiles::attach(AiProfile::query()->where('key', 'general')->firstOrFail(), AiModel::create(['provider_id' => $provider->id, 'litellm_model_name' => 'hub-general', 'upstream_model' => 'fake/hub-general', 'display_name' => 'hub-general', 'enabled' => true, 'health' => 'UNKNOWN',
            'capabilities' => ['chat' => ['v' => true, 'src' => 'litellm']], 'limits' => ['context_window' => ['v' => 32000, 'src' => 'litellm']], 'params' => [],
            'pricing' => ['input_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]));
        Http::fake(function ($req) {
            $this->sent[] = json_encode(json_decode((string) $req->body(), true), JSON_UNESCAPED_UNICODE);

            return Http::response(LiteLlmFixtures::answer(json_encode($this->reply, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()), 200);
        });
        $this->hubSetting(AnalysisDraft::SETTING, '1');
        $this->hubSetting('reports.project_digest_profile', 'general');

        $other = $this->company('شركة باء');
        $this->on($other);
        $this->project('مشروعُ باء 889977', [], $other);
        $this->project('فرع الجهراء', ['progress' => 60, 'budget' => 987654]);
        Issue::create(['title' => 'تأخر التوصيل', 'company_id' => $this->co->id, 'kind' => 'مشكلة', 'status' => 'مفتوح']);
        $this->p = PlanDesk::start($this->writer, (string) $this->co->id, 'خطة', '2026-01-01', '2026-12-31');
    }

    /** رمزُ السجل كما أُرسل */
    private function ref(string $title): string
    {
        preg_match('/\\\\?"ref\\\\?":\s*\\\\?"(R\d+)\\\\?"[^{}]*' . preg_quote($title, '/') . '/u', $this->sent[0], $m);

        return $m[1] ?? $this->fail('لم يُرسل: ' . $title);
    }

    public function test_ما_لا_يسنده_سجلٌّ_يسقط_والباقي_ينتظر_إنساناً(): void
    {
        AnalysisDraft::write($this->writer, $this->p);   // الأولى لمعرفة الرموز
        $issue = $this->ref('تأخر التوصيل');
        $project = $this->ref('فرع الجهراء');
        foreach (['889977', '987654', $this->writer->email] as $secret) $this->assertStringNotContainsString($secret, $this->sent[0], 'خرج ما لا يخرج');

        $this->reply = ['points' => [
            ['place' => 'weakness', 'text' => 'التوصيل يتأخر، وهناك مشكلة مفتوحة عنه.', 'refs' => [$issue]],
            ['place' => 'strength', 'text' => 'فرع الجهراء عند 60%.', 'refs' => [$project]],
            ['place' => 'strength', 'text' => 'فرع الجهراء عند 95%.', 'refs' => [$project]],
            ['place' => 'threat', 'text' => 'السوق ينكمش.', 'refs' => []],
            ['place' => 'threat', 'text' => 'منافس جديد.', 'refs' => ['R999']],
            ['place' => 'legal', 'text' => 'قانون جديد.', 'refs' => [$issue]],
        ]];
        $this->actingAs($this->writer)->post(route('strategy.act', $this->p->id), ['do' => 'suggest'])->assertSessionHasNoErrors();
        $points = PlanDesk::latest($this->p)->points()->get();
        $this->assertSame(['التوصيل يتأخر، وهناك مشكلة مفتوحة عنه.', 'فرع الجهراء عند 60%.'], $points->pluck('text')->all());
        $this->assertTrue($points->every(fn (Point $x) => $x->suggested && $x->by_ai));

        // لا تدخل الخطة، ولا تُرسل الخطةُ وهي معلّقة
        $this->get(route('strategy.show', $this->p->id))->assertOk()->assertDontSee('التوصيل يتأخر');
        $this->get(route('strategy.edit', $this->p->id))->assertOk()->assertSee('التوصيل يتأخر')->assertSee('تأخر التوصيل')->assertSee('لم تُحسم');
        $this->post(route('strategy.act', $this->p->id), ['do' => 'accept', 'key' => $points[0]->key])->assertSessionHasNoErrors();
        $this->post(route('strategy.act', $this->p->id), ['do' => 'drop', 'part' => 'points', 'key' => $points[1]->key])->assertSessionHasNoErrors();
        $this->get(route('strategy.show', $this->p->id))->assertSee('التوصيل يتأخر')->assertSee('بدليل')->assertSee('اقترحه الذكاء وقبله إنسان');
        $this->assertSame((string) $this->writer->id, (string) Point::sole()->accepted_by);
    }

    public function test_مطفأةٌ_افتراضاً_وبلا_سجلاتٍ_لا_نداء(): void
    {
        $this->hubSetting(AnalysisDraft::SETTING, '0');
        $this->actingAs($this->writer)->get(route('strategy.edit', $this->p->id))->assertOk()->assertDontSee('اكتب مسودة من سجلاتنا');
        $this->post(route('strategy.act', $this->p->id), ['do' => 'suggest'])->assertSessionHasErrors('plan');
        $this->hubSetting(AnalysisDraft::SETTING, '1');
        $few = $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1]]);
        $this->actingAs($few)->post(route('strategy.act', $this->p->id), ['do' => 'suggest'])->assertSessionHasErrors('plan');
        $this->assertSame([], $this->sent);
    }
}
