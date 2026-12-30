<?php

namespace Tests\Feature\Review15;

use App\Models\AiProvider;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-013 وC-014: `ContactDetails` يحكم على نصِّ السؤال وحدَه، فما يفوته يخرج وما يخطئ فيه يُردّ سؤالُه */
class ContactShapesTest extends AskReadyCase
{
    private const YEARS = ['قارن مبيعات 2025-2026', 'كم ميزانية العام المالي 2024 - 2025؟', 'مبيعات 2024 2025 2026 بالمقارنة', 'العقود بين 1000 - 5000 دينار'];

    /** @var list<string> */
    private array $sent = [];

    private function ask(string $q): array
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function ($req) {
            $this->sent[] = (string) json_encode(json_decode((string) $req->body(), true)['messages'] ?? [], JSON_UNESCAPED_UNICODE);

            return Http::response(LiteLlmFixtures::answer('لا أعرف.', LiteLlmFixtures::usage()));
        });

        return AskPipeline::ask($q, $this->owner, new LiteLlmAskGenerator());
    }

    /** هواتفُ الكويت والبحرين وقطر وعُمان ثماني خانات */
    public function test_هاتفٌ_من_ثماني_خاناتٍ_وبطاقةٌ_وآيبانٌ_في_السؤال_تبلغ_مزوّداً_سقفُه_سري(): void
    {
        AiProvider::query()->update(['max_classification' => C::CONFIDENTIAL]);
        $this->assertSame(AskFailures::ABOVE_CEILING, $this->ask('هاتف العميل 99887766')['failure'], 'بهذه الصيغة يُردّ');

        $left = [];
        foreach (['اتصل على 99887766' => '99887766', 'لمن الرقم 99887766؟' => '99887766', 'كلّم العميل ٩٩٨٨٧٧٦٦' => '٩٩٨٨٧٧٦٦', 'رقمي 55512345 سجّله' => '55512345',
            'رقم حسابه 123456789012' => '123456789012', 'بطاقته 4111 1111 1111 1111' => '4111 1111 1111 1111', 'حوّل إلى kw81cbku0000000000001234560101' => 'kw81cbku'] as $q => $n) {
            $this->ask($q);
            if (str_contains(implode($this->sent), $n)) $left[] = $q;
        }
        $this->assertSame([], $left);
    }

    public function test_مدى_سنواتٍ_أو_مبالغ_في_السؤال_يُردّ_كأنه_هاتف(): void
    {
        AiProvider::query()->update(['max_classification' => C::CONFIDENTIAL]);
        $refused = array_values(array_filter(self::YEARS, fn (string $q) => $this->ask($q)['failure'] === AskFailures::ABOVE_CEILING));
        $this->assertSame([], $refused);
    }

    /** والنموذجُ لا يعرف عن أيِّ سنةٍ سُئل */
    public function test_ومع_إخفاء_الأرقام_تخرج_السنواتُ_رمزاً(): void
    {
        Settings::put('ai.hide_names', Minimiser::NUMBERS, 'test');
        $blind = array_values(array_filter(self::YEARS, function (string $q) {
            $this->ask($q);

            return str_contains(implode($this->sent), '[[T1]]');
        }));
        $this->assertSame([], $blind);
    }
}
