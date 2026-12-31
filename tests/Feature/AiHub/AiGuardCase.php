<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\TestCase;

/** بوّابةٌ مزيّفةٌ جاهزة، وغرضُ «عام» بنموذجين من مزوّدين: `hub-first` ثم `hub-second` */
abstract class AiGuardCase extends TestCase
{
    /** @var list<array<string, mixed>> متونُ ما خرج */
    protected array $sent = [];

    protected AiProfile $profile;

    protected AiProvider $first;

    protected AiProvider $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();

        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        foreach (['ai.enabled', 'ai.probe_ok', 'ai.generation_ok'] as $k) Settings::put($k, '1', 'test');
        Settings::put('ai.probe_fp', AiGateway::fingerprint(), 'test');
        Settings::put('ai.generation_fp', AiGateway::fingerprint(), 'test');
        FeatureRegistry::flush();
        AiProfiles::seed();
        $this->profile = AiProfile::query()->where('key', 'general')->firstOrFail();
        $this->first = $this->provider('مزوّد أول', 'hub-first');
        $this->second = $this->provider('مزوّد ثان', 'hub-second');
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"ok":true}', LiteLlmFixtures::usage())));
    }

    /** مزوّدٌ ونموذجُه في ذيل السلسلة */
    protected function provider(string $label, string $model): AiProvider
    {
        $p = AiProvider::create(['catalog_key' => 'openai', 'label' => $label, 'enabled' => true, 'credential_name' => 'hub-' . $model, 'credential_state' => 'configured']);
        $m = AiModel::create(['provider_id' => $p->id, 'litellm_model_name' => $model, 'upstream_model' => 'fake/' . $model, 'display_name' => $model,
            'enabled' => true, 'health' => 'UNKNOWN', 'params' => [],
            'capabilities' => ['chat' => ['v' => true, 'src' => 'litellm'], 'tools' => ['v' => true, 'src' => 'litellm']],
            'limits' => ['context_window' => ['v' => 128000, 'src' => 'litellm']],
            'pricing' => ['input_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach($this->profile, $m);

        return $p;
    }

    /** ما تردّ به البوّابةُ من الآن. ومتنُ كلِّ نداءٍ في `$sent` */
    protected function answers(\Closure $reply): void
    {
        Http::swap(new Factory());
        $this->sent = [];
        Http::fake(function ($req) use ($reply) {
            $this->sent[] = (array) json_decode((string) $req->body(), true);

            return $reply($req, count($this->sent));
        });
    }

    protected function ceiling(AiProvider $p, ?string $level): void
    {
        $p->forceFill(['max_classification' => $level])->save();
    }

    /** ميزةٌ بلا مستخدم، كالجولة المجدولة */
    protected function trip(string $feature, int $maxCalls = 4): GovernedCompletion
    {
        $gov = GovernedCompletion::authorize(null, $this->profile, $feature, 'corr-' . $feature)['gov'];

        return GovernedCompletion::open($this->profile, $gov, ['feature' => $feature, 'max_calls' => $maxCalls, 'max_output' => 200, 'in_tokens' => 50]);
    }

    /** نداءٌ يعلن درجةَ ما يحمله كما تفعل كلُّ ميزة. والافتراضُ «عام»، فتبقى درجةُ الميزة وحدَها @return array{ok: bool, code?: string} */
    protected function say(GovernedCompletion $gc, string $text = 'لخّص', string $level = Classification::PUBLIC): array
    {
        return $gc->carrying($level)->call(['messages' => [['role' => 'user', 'content' => $text]]], mb_strlen($text));
    }
}
