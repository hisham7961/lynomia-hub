<?php

namespace Tests\Feature\Review15;

use App\Models\AiUsageEvent;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AiHub\AiGuardCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** النشرُ يضع الشيفرةَ أوّلاً، ثم نسخةٌ احتياطية، ثم `migrate` (`.cpanel.yml`). وقاعدةُ المستودع: هجرةٌ متأخرةٌ تُنقص ميزةً ولا تُطفئ نظاماً (`DeployWithoutMigrateTest`) */
class CodeFirstTest extends AiGuardCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2027_01_03_000103_ai_late_bills', '2027_01_03_000102_create_ai_breakers_table', '2027_01_03_000101_ai_outbound_ceilings'] as $f) {
            (require database_path("migrations/{$f}.php"))->down();
        }
        SchemaCache::flush();
        Cache::flush();
        self::forgetColumns();
    }

    protected function tearDown(): void
    {
        self::forgetColumns();
        parent::tearDown();
    }

    /** كلُّ طلبٍ في الإنتاج يسأل عن أعمدة الجدول من جديد، وهنا تبقى من اختبارٍ إلى الذي بعده */
    private static function forgetColumns(): void
    {
        (new \ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    /** LiteLLM يعيد `x-litellm-call-id` مع كلِّ جواب. وعلى MariaDB تُنهي `down()` معاملةَ الاختبار، فيظهر الخطأُ نفسُه «SAVEPOINT trans2 does not exist» */
    public function test_قبل_الهجرة_يسقط_كلُّ_نداءِ_ذكاءٍ_بخطأ_قاعدةٍ_بعد_أن_دُفع_ثمنُه(): void
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('جوابٌ عاديّ.', LiteLlmFixtures::usage()), 200, ['x-litellm-call-id' => 'abc-123']));
        $gc = $this->trip('assist');
        try {
            $r = $this->say($gc);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 120)];
        }

        $this->assertCount(1, $this->sent);
        $this->assertSame([true, 'ok'], [$r['ok'], AiUsageEvent::query()->sole()->status], (string) ($r['error'] ?? $r['code'] ?? ''));
    }

    public function test_قبل_الهجرة_تسقط_صفحةُ_الاستهلاك(): void
    {
        $this->assertSame(200, $this->actingAs($this->owner)->get(route('ai.usage'))->status());
    }
}
