<?php

namespace Tests\Feature\AiHub;

use App\Models\AiBudget;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Support\Ai\Catalog\AiProbes;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiCost;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\TestCase;

/**
 * **الفحوصُ المدفوعةُ B وD وE من البابِ المحكوم** (عيبا الجرد D-02 وD-06).
 *
 * كان B ينادي البوّابةَ بلا حجزٍ ولا صفِّ دفتر، وD/E يُنفَّذان والتكاملُ مطفأٌ من الإعدادات.
 */
class AiProbeGovernanceTest extends TestCase
{
    private AiModel $model;

    /** @var list<string> */
    private array $urls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        Settings::put('ai.enabled', '1', 'test');

        $provider = AiProvider::create(['catalog_key' => 'openai', 'label' => 'مزوّدُ الاختبار', 'enabled' => true,
            'credential_name' => 'hub-probe-gov', 'credential_state' => 'configured']);
        $this->model = AiModel::create(['provider_id' => $provider->id, 'litellm_model_name' => 'hub-general',
            'upstream_model' => 'fake/one', 'display_name' => 'hub-general', 'enabled' => false, 'health' => 'UNKNOWN',
            'pricing' => ['input_per_1k' => ['v' => 1.0, 'src' => 'litellm'], 'output_per_1k' => ['v' => 1.0, 'src' => 'litellm']]]);

        Http::fake(function ($req) {
            $this->urls[] = (string) parse_url($req->url(), PHP_URL_PATH);

            return str_contains($req->url(), '/health/')
                ? Http::response(['status' => 'success'], 200)
                : Http::response(LiteLlmFixtures::answer('ok', LiteLlmFixtures::usage(7, 2)), 200, ['x-litellm-response-cost' => '0.0042']);
        });
    }

    private function budget(int $limit): AiBudget
    {
        return AiBudget::create(['key' => 'probe-cap', 'label' => 'سقفُ الفحوص', 'scope_type' => 'global', 'period' => 'monthly',
            'limit_micro' => $limit, 'currency' => 'USD', 'enforce' => true, 'enabled' => true]);
    }

    public function test_فحصُ_الاعتمادِ_يكتب_صفَّ_دفترٍ_ويُنزل_كلفتَه_المقدَّرة(): void
    {
        $b = $this->budget(10_000_000);

        $this->assertTrue(AiProbes::b($this->model, 'chat', true)['up']);

        $rows = AiUsageEvent::query()->orderBy('id')->get();
        $this->assertCount(1, $rows, 'فحصٌ مدفوعٌ بلا أثرٍ في الدفتر');
        $this->assertSame(['probe', 'ok', AiCost::ESTIMATED], [$rows[0]->feature, $rows[0]->status, $rows[0]->cost_source],
            'البوّابةُ لا تُبلِّغ كلفةَ هذا المسار — فتُقيَّد بالتقديرِ موسوماً');
        $this->assertGreaterThan(0, (int) $rows[0]->cost_micro);
        $s = AiBudgets::status($b->fresh());
        $this->assertSame([(int) $rows[0]->cost_micro, 0, 1], [$s['spent_micro'], $s['reserved_micro'], $s['requests']]);
    }

    public function test_ميزانيّةٌ_ممتلئةٌ_تمنع_فحصَ_الاعتمادِ_قبل_أيِّ_نداء(): void
    {
        $this->budget(1);

        $r = AiProbes::b($this->model, 'chat', true);

        $this->assertNull($r['up']);
        $this->assertStringContainsString('سقفُ الفحوص', (string) $r['error']);
        $this->assertSame([], $this->urls, 'نداءٌ مدفوعٌ خرج فوق السقف');
        $this->assertSame('configured', (string) $this->model->provider->fresh()->credential_state);
    }

    public function test_إطفاءُ_التكاملِ_يوقف_الفحوصَ_المدفوعةَ_الثلاثة(): void
    {
        Settings::put('ai.enabled', '0', 'test');

        foreach ([AiProbes::b($this->model, 'chat', true), AiProbes::d($this->model, true),
            AiProbes::e($this->model, 'tools', true)] as $r) {
            $this->assertNull($r['up']);
            $this->assertStringContainsString('مطفأ', (string) $r['error']);
        }
        $this->assertSame([], $this->urls);
        $this->assertSame(0, AiUsageEvent::query()->count());
    }

    /** وترويسةُ الكلفةِ كانت تُهمَل في الفاحص فيُقيَّد ما حُسب لا ما أبلغته البوّابة */
    public function test_كلفةُ_التوليدِ_من_ترويسةِ_البوّابة(): void
    {
        $this->assertTrue(AiProbes::d($this->model, true)['up']);

        $row = AiUsageEvent::query()->sole();
        $this->assertSame([4200, AiCost::REPORTED], [(int) $row->cost_micro, $row->cost_source]);
    }
}
