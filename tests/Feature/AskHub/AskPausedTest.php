<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiUsageEvent;
use App\Models\AskThread;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Gateway\AiBreaker;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (C-010) بوّابةٌ متوقّفة: يُجاب السائلُ فوراً بمتى تعود، على الويب والجوال، بلا نداء ولا صفٍّ في الدفتر */
class AskPausedTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    public function test_السائلُ_يعرف_متى_تعود(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        Http::fake();
        $token = $this->mobileLogin($this->asker)['access_token'];
        for ($i = 0; $i < AiBreaker::FAILURES; $i++) AiBreaker::heard(false);
        $this->travel(15)->seconds();

        $m = $this->postJson('/api/mobile/v1/ask', ['q' => 'كم مشروعاً لدينا؟'], $this->bearer($token))->assertOk()->json('data');
        $this->assertSame([false, AskFailures::GATEWAY_PAUSED], [$m['ok'], $m['failure']]);
        $this->assertStringEndsWith('نجرّبها ثانيةً بعد 45 ثانية.', $m['message']);

        $html = (string) $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كم مشروعاً لدينا؟'])->assertOk()->getContent();
        $this->assertStringContainsString('نجرّبها ثانيةً بعد 45 ثانية.', $html);
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageEvent::query()->count());

        // والمحفوظُ يقول ما وقع بلا موعدٍ مضى
        $thread = AskThread::query()->where('user_id', $this->asker->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame([AskFailures::GATEWAY_PAUSED], array_values(array_unique(array_column(AskMemory::turns($this->asker, $thread), 'failure'))));
        $this->travel(5)->minutes();
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $thread->id]))->assertOk()
            ->assertSee('فتوقّف الإرسالُ إليها مؤقّتاً')->assertDontSee('نجرّبها ثانيةً');
    }
}
