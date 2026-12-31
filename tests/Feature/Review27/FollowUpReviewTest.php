<?php

namespace Tests\Feature\Review27;

use App\Models\AiCommitment;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProvider;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Ai\FollowUp\CommitmentsElsewhere;
use App\Support\Ai\FollowUp\FollowUpSender;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ لدفعة 5r: المتابعةُ من المحاضر والتعليقات (C-046). كلُّ اختبارٍ هنا يفشل على الدفعة */
class FollowUpReviewTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    private array $reply = [];

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-28 11:00:00'));
        $this->seedCore();
        Cache::flush();
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        Settings::put('ai.gateway_key', 'sk-admin-test-key-000111222333', 'test');
        foreach (['ai.enabled', 'ai.probe_ok', 'ai.generation_ok'] as $k) Settings::put($k, '1', 'test');
        Settings::put('ai.probe_fp', AiGateway::fingerprint(), 'test');
        Settings::put('ai.generation_fp', AiGateway::fingerprint(), 'test');
        FeatureRegistry::flush();
        AiProfiles::seed();
        $provider = AiProvider::create(['catalog_key' => 'openai', 'label' => 'مزوّد', 'enabled' => true, 'credential_name' => 'hub-r27', 'credential_state' => 'configured']);
        $model = AiModel::create(['provider_id' => $provider->id, 'litellm_model_name' => 'hub-general', 'upstream_model' => 'fake/hub-general', 'display_name' => 'hub-general', 'enabled' => true, 'health' => 'UNKNOWN',
            'capabilities' => ['chat' => ['v' => true, 'src' => 'litellm'], 'tools' => ['v' => true, 'src' => 'litellm']], 'limits' => ['context_window' => ['v' => 32000, 'src' => 'litellm']], 'params' => [],
            'pricing' => ['input_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', 'general')->firstOrFail(), $model);
        Http::fake(function ($request) {
            $this->sent[] = (string) json_encode(json_decode((string) $request->body(), true), JSON_UNESCAPED_UNICODE);

            return Http::response(LiteLlmFixtures::answer((string) json_encode(['commitments' => $this->reply], JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()));
        });
        $this->hubSetting('followup.enabled', '1');
        $this->hubSetting('reports.project_digest_profile', 'general');
        $this->worker = $this->user('سالم العامل');
    }

    private function user(string $name, array $x = []): User
    {
        return User::create($x + ['name' => $name, 'email' => Str::random(8) . '@r27.local', 'password' => 'Secret!2026x', 'role_id' => $this->employee->role_id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function minutes(int $heldDaysAgo): string
    {
        $id = (string) Str::uuid();
        DB::table('meetings')->insert(['id' => $id, 'title' => 'اجتماع', 'dt' => now()->subDays($heldDaysAgo), 'notes' => 'يتولى سالم العامل تجهيز عرض الأسعار.', 'parts' => json_encode([$this->worker->id]),
            'created_at' => now()->subDays($heldDaysAgo), 'updated_at' => now()->subDay()]);
        $this->reply = [['who' => 'سالم العامل', 'what' => 'تجهيز عرض الأسعار', 'due' => null, 'quote' => 'يتولى سالم العامل تجهيز عرض الأسعار']];
        $this->hubSetting('followup.minutes', '1');

        return $id;
    }

    private function comment(User $by, string $on, string $body): void
    {
        DB::table('comments')->insert(['id' => (string) Str::uuid(), 'module' => 'tasks', 'record_id' => $on, 'user_id' => $by->id, 'body' => $body, 'created_at' => now()->subDays(2)]);
        $this->hubSetting('followup.comments', '1');
    }

    private function task(array $x = []): string
    {
        $id = (string) Str::uuid();
        DB::table('tasks')->insert($x + ['id' => $id, 'title' => 'مهمّة', 'status' => 'جديدة', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_تعديلُ_محضرٍ_عُقد_قبل_أكثر_من_شهرٍ_يُسقط_المتابِعَ_كلَّه_في_كلِّ_جولة(): void
    {
        $m = $this->minutes(40);
        $gc = null;
        $this->assertSame(1, CommitmentsElsewhere::run($gc)['found']);
        DB::table('meetings')->where('id', $m)->update(['updated_at' => now()->subHour()]);

        $this->artisan('hub:followup')->assertSuccessful();
        $this->assertSame(1, AiCommitment::query()->count());
    }

    public function test_محضرٌ_قديمٌ_صُحّح_أمس_يُسأل_صاحبُه_عن_وعدٍ_مضى_عليه_أربعةُ_أشهر(): void
    {
        $this->minutes(120);
        $gc = null;
        CommitmentsElsewhere::run($gc);
        FollowUpSender::run();
        $this->assertSame(0, HubNotification::query()->where('user_id', $this->worker->id)->where('kind', 'followup')->count());
    }

    public function test_من_سُحب_عنه_المحضرُ_يصله_ما_قيل_فيه_بإشعارٍ_ويقرؤه_في_متابعاتي(): void
    {
        $this->minutes(6);
        $gc = null;
        $this->assertSame(1, CommitmentsElsewhere::run($gc)['found']);
        $this->worker->role->forceFill(['matrix' => ['meetings' => ['v' => 0]] + (array) $this->worker->role->matrix])->save();
        $this->assertFalse(CommitmentsElsewhere::sees($this->worker->fresh(), 'meetings', (string) AiCommitment::query()->sole()->source_id));

        FollowUpSender::run();
        $told = HubNotification::query()->where('user_id', $this->worker->id)->where('kind', 'followup')->pluck('text')->implode(' ');
        $page = (string) $this->actingAs($this->worker->fresh())->get(route('followups.mine'))->assertOk()->getContent();
        $this->assertStringNotContainsString('تجهيز عرض الأسعار', $told . $page);
    }

    public function test_تعليقُ_العميل_يخرج_إلى_مزوّد_الذكاء(): void
    {
        $client = $this->user('عميل', ['account_type' => 'client']);
        $this->comment($client, $this->task(), 'سأحوّل الدفعة غداً 771234');
        $gc = null;
        CommitmentsElsewhere::run($gc);
        $this->assertStringNotContainsString('771234', implode(' ', $this->sent));
    }

    public function test_تعليقٌ_على_سجلٍّ_محذوفٍ_يخرج_إلى_مزوّد_الذكاء(): void
    {
        $this->comment($this->worker, $this->task(['deleted_at' => now()->subDay()]), 'سأنهي الأمر غداً 771234');
        $gc = null;
        CommitmentsElsewhere::run($gc);
        $this->assertStringNotContainsString('771234', implode(' ', $this->sent));
    }
}
