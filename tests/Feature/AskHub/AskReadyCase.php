<?php

namespace Tests\Feature\AskHub;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\Company;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\Settings;
use Illuminate\Support\Str;
use Tests\TestCase;

/** مساعدٌ جاهزٌ وسائلٌ معزولٌ بشركةٍ واحدة من اثنتين — أساسُ اختباراتِ المنسّق (كإعدادِ `AskPipelineTest`) */
abstract class AskReadyCase extends TestCase
{
    protected Company $alpha;
    protected Company $beta;
    protected User $asker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();

        $this->alpha = Company::create(['name_ar' => 'شركةُ ألِف']);
        $this->beta  = Company::create(['name_ar' => 'شركةُ باء']);

        Project::create(['name' => 'مشروعُ ألِف 771234', 'company_id' => $this->alpha->id]);
        Project::create(['name' => 'مشروعُ باء 889977',  'company_id' => $this->beta->id]);

        $this->asker = $this->scopedUser('pipeline@ask.local', [$this->alpha->id]);
        $this->ready();
    }

    protected function scopedUser(string $email, array $companies, ?array $modules = null): User
    {
        $modules = $modules ?? array_keys(config('hub.modules'));
        $matrix  = collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 0, 'e' => 0, 'd' => 0]])->all();

        $role = Role::create(['name' => 'سائلٌ ' . Str::random(5), 'scope' => 'all',
            'flags' => [AskPolicy::FLAG => 1], 'matrix' => $matrix]);

        return User::create(['name' => 'سائل', 'email' => $email, 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(),
            'companies' => $companies]);
    }

    /** يجعل `AskPolicy::ready()` صادقاً بلا مزوّدٍ حقيقيٍّ ولا كلفة */
    protected function ready(): void
    {
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        Settings::put('ai.enabled', '1', 'test');
        Settings::put('ai.probe_ok', '1', 'test');
        Settings::put('ai.probe_fp', AiGateway::fingerprint(), 'test');

        Settings::put('ai.generation_ok', '1', 'test');
        Settings::put('ai.generation_fp', AiGateway::fingerprint(), 'test');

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
                'chat'  => ['v' => true, 'src' => 'litellm'],
                'tools' => ['v' => true, 'src' => 'litellm'],
            ],
            'limits'  => ['context_window' => ['v' => 32000, 'src' => 'litellm']],
            'params'  => [],
            'pricing' => [
                'input_per_1k'  => ['v' => 0.001, 'src' => 'litellm'],
                'output_per_1k' => ['v' => 0.001, 'src' => 'litellm'],
                'currency' => 'USD', 'unit' => 'per_1k_tokens',
            ],
        ]);

        AiProfiles::attach(AiProfile::query()->where('key', AskPolicy::PROFILE)->firstOrFail(), $model);
    }
}
