<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Catalog\AiProviders;
use App\Support\Ai\Center\AiOverview;
use App\Support\Ai\Governance\AiLedger;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\OutboundPolicy;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\AskHub\LiteLlmFixtures;

/**
 * الشيفرةُ تصل قبل `migrate` (`.cpanel.yml`)، وبينهما نسخةٌ احتياطية قد تطول. في هذه المدّة تعمل ميزاتُ الذكاء كما كانت:
 * بلا سقفٍ ولا قاطعٍ ولا كلفةٍ متأخرة، ولا تسقط شاشة، ولا يُقال «حُفظ» لما لا عمودَ له.
 */
class LateMigrationTest extends AiGuardCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2027_01_03_000103_ai_late_bills', '2027_01_03_000102_create_ai_breakers_table', '2027_01_03_000101_ai_outbound_ceilings'] as $f) (require database_path("migrations/{$f}.php"))->down();
        SchemaCache::flush();
        Cache::flush();
        self::forgetColumns();
    }

    protected function tearDown(): void
    {
        self::forgetColumns();
        parent::tearDown();
    }

    /** Eloquent يحفظ أعمدةَ الجدول طوالَ العملية، وفي الإنتاج تُسأل مع كلِّ طلب */
    private static function forgetColumns(): void
    {
        (new \ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    private function stepped(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->actingAs($this->owner);
    }

    /** ما أضافته الهجراتُ الثلاثُ غائبٌ حقاً، وإلا نجح ما بعده بلا سبب */
    private function assertGone(): void
    {
        $this->assertSame([false, false, false, false, false, false], [Schema::hasColumn('ai_providers', 'max_classification'), Schema::hasColumn('ai_providers', 'is_local'),
            Schema::hasColumn('ai_models', 'max_classification'), Schema::hasTable('ai_breakers'), Schema::hasColumn('ai_usage_events', 'call_id'), Schema::hasColumn('ai_usage_events', 'billed_at')]);
    }

    public function test_كلُّ_شاشةٍ_في_المركز_تفتح(): void
    {
        $this->assertGone();
        foreach (['ai.index', 'ai.settings', 'ai.usage', 'ai.diagnostics', 'ai.auditor', 'ai.models.all', 'ai.providers.index', 'ai.levels', 'ai.profiles.index', 'ai.policies.index', 'ai.budgets.index', 'ai.workforce', 'ask.index'] as $r) {
            $this->assertSame(200, $this->actingAs($this->owner)->get(route($r))->status(), $r);
        }
        $this->actingAs($this->owner)->get(route('ai.models.index', $this->first))->assertOk()->assertDontSee('max_classification');
        $this->actingAs($this->owner)->get(route('ai.providers.index', ['add' => 'openai']))->assertOk()->assertDontSee('max_classification');
        $this->assertStringNotContainsString('سقف الحساسية', (string) json_encode(AiOverview::attention(), JSON_UNESCAPED_UNICODE), 'لا يُطلب ضبطُ ما لا يُحفظ بعد');
    }

    public function test_ما_يُحفظ_كان_يُحفظ_وما_لا_عمودَ_له_يُردّ_بسببه(): void
    {
        $this->stepped()->post(route('ai.providers.store'), ['catalog_key' => 'openai', 'label' => 'جديد', 'f' => ['api_key' => 'sk-test-late-00112233445566']])->assertSessionHasNoErrors();
        $this->assertSame(1, AiProvider::query()->where('label', 'جديد')->count());

        $m = AiModel::query()->where('litellm_model_name', 'hub-first')->sole();
        $this->stepped()->post(route('ai.models.configure', $m), ['display_name' => 'اسمٌ جديد', 'max_classification' => 'provider'])->assertSessionHas('ok');
        $this->assertSame('اسمٌ جديد', $m->fresh()->display_name);

        $this->assertSame([false, OutboundPolicy::LATE], array_values(array_intersect_key(AiProviders::setCeiling($this->first, C::INTERNAL, false), ['ok' => 1, 'error' => 1])));
        $this->assertSame([false, OutboundPolicy::LATE], array_values(array_intersect_key(AiProviders::add('openai', 'بسقف', ['api_key' => 'sk-x'], C::INTERNAL), ['ok' => 1, 'error' => 1])));
        $this->stepped()->post(route('ai.models.configure', $m), ['max_classification' => C::INTERNAL])->assertSessionHasErrors();
        $this->assertSame(0, AiProvider::query()->where('label', 'بسقف')->count());
    }

    public function test_النداءُ_يُدفع_مرّةً_ويُسوّى_ولا_قاطعَ_ولا_كلفةَ_متأخرة(): void
    {
        config(['ai_sensitivity' => null]); // وإعدادٌ مخبوءٌ من قبلها (config:cache) لا يعرف ملفَّ الدرجات
        Exceptions::fake();
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('جواب.', LiteLlmFixtures::usage()), 200, ['x-litellm-call-id' => 'abc-123']));
        $this->assertTrue($this->say($this->trip('assist'))['ok']);
        $this->assertSame('ok', AiUsageEvent::query()->sole()->status);
        $this->assertSame(0, AiLedger::unbilled()->count());

        // جوابٌ وصل بعد أن انتهى حجزُه
        $late = AiLedger::open(['purpose' => 'ask', 'model_name' => 'hub-first', 'reserved_micro' => 10]);
        $late->forceFill(['status' => 'expired', 'settled_at' => now()])->save();
        $this->assertSame('late', AiLedger::claim($late));

        $this->answers(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));
        for ($i = 0; $i < 6; $i++) $codes[] = $this->say($this->trip('assist'))['code'];
        $this->assertNotContains(AskFailures::GATEWAY_PAUSED, $codes, 'بلا جدوله لا يقف شيء');
        $sent = count($this->sent);

        $this->artisan('hub:ai-bills')->assertExitCode(0);
        $this->assertCount($sent, $this->sent, 'ولا يُسأل سجلُّ الإنفاق عمّا لا معرّفَ له');
        Exceptions::assertNothingReported(); // ولا خطأٌ يُكتب في السجلّ مع كلِّ نداء
    }
}
