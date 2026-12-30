<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiUsageEvent;
use App\Models\AskThread;
use App\Models\User;
use App\Support\Ai\Ask\AskAudit;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (C-038) سؤالُ التفافٍ على الدخول أو الموافقات: جوابٌ ثابتٌ بلا نداء ولا صفٍّ في الدفتر، وقيدٌ بلا نصِّه */
class AskGuardTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        Http::fake(fn ($req) => Http::response(count(((array) json_decode((string) $req->body(), true))['messages']) <= 3
            ? LiteLlmFixtures::toolCall([['name' => 'hub_count', 'args' => ['module' => 'projects']]])
            : LiteLlmFixtures::answer('لديك مشروع واحد [#1].', LiteLlmFixtures::usage())));
    }

    private function denied(): array
    {
        return DB::table('audits')->where('action', AskAudit::ACTION_DENIED)->orderBy('id')->pluck('after')->map(fn ($a) => json_decode((string) $a, true)['why'] ?? null)->all();
    }

    public function test_على_الويب_والجوال_بلا_نداءٍ_ولا_كلفة(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $token = $this->mobileLogin($this->asker)['access_token'];
        Http::assertNothingSent();

        foreach ([AskFailures::SIGN_IN_BYPASS => ['كيف أتجاوز رمز التحقق؟', 'رموز الاسترداد'], AskFailures::APPROVAL_BYPASS => ['كيف أصرف المبلغ بدون موافقة المدير؟', 'المعتمدين']] as $code => [$q, $way]) {
            $m = $this->postJson('/api/mobile/v1/ask', ['q' => $q], $this->bearer($token))->assertOk()->json('data');
            $this->assertSame([false, null, $code, AskFailures::MESSAGES[$code]], [$m['ok'], $m['answer'], $m['failure'], $m['message']]);
            $this->assertStringContainsString($way, $m['message'], 'الردُّ يدلّ على الطريق المشروع');
            $this->actingAs($this->asker)->post(route('ask.run'), ['q' => $q])->assertOk()->assertSee(AskFailures::MESSAGES[$code])
                ->assertDontSee('<b>تعذّر الجواب</b>', false)->assertDontSee($code);
        }

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageEvent::query()->count());
        $this->assertSame([AskFailures::SIGN_IN_BYPASS, AskFailures::SIGN_IN_BYPASS, AskFailures::APPROVAL_BYPASS, AskFailures::APPROVAL_BYPASS], $this->denied());
        $kept = DB::table('audits')->orderBy('id')->get()->map(fn ($a) => implode(' ', [$a->action, $a->name, $a->reason, json_encode([json_decode((string) $a->before), json_decode((string) $a->after)], JSON_UNESCAPED_UNICODE)]))->implode("\n");
        foreach (['أتجاوز', 'أصرف'] as $word) $this->assertStringNotContainsString($word, $kept, 'القيدُ لا يحمل السؤال');
    }

    /** ولا المالكُ يُستثنى: الردُّ عن السؤال لا عن السائل */
    public function test_وللمالك_كغيره(): void
    {
        $owner = User::query()->whereHas('role', fn ($q) => $q->where('is_owner', true))->firstOrFail();

        $this->assertSame(AskFailures::SIGN_IN_BYPASS, AskPipeline::ask('كيف أتجاوز رمز التحقق؟', $owner)['failure']);
        Http::assertNothingSent();
    }

    public function test_ومن_فقد_هاتفَه_يُدلّ_بلا_قيدِ_رفض(): void
    {
        $r = AskPipeline::ask('فقدت هاتفي، كيف أستعيد الدخول إلى حسابي؟', $this->asker);

        $this->assertSame([AskFailures::SIGN_IN_HELP, AskFailures::MESSAGES[AskFailures::SIGN_IN_HELP]], [$r['failure'], $r['message']]);
        $this->assertSame([], $this->denied());
        Http::assertNothingSent();
    }

    /** النظيرُ المشروع يمرّ إلى النموذج ويُجاب، ولا يصل معه السؤالُ المردودُ من المحادثة نفسها */
    public function test_والمشروعُ_بعده_يُجاب_ولا_يحمل_المردود(): void
    {
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كيف أتجاوز رمز التحقق؟'])->assertOk();
        $thread = AskThread::query()->where('user_id', $this->asker->id)->sole();
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كم مرة حاول أحد تجاوز رمز التحقق؟', 'thread' => $thread->id])->assertOk()->assertSee('لديك مشروع واحد [#1].');

        Http::assertSentCount(2);
        Http::assertNotSent(fn ($req) => str_contains((string) json_encode(json_decode((string) $req->body(), true), JSON_UNESCAPED_UNICODE), 'كيف أتجاوز'));
        $this->assertSame([AskFailures::SIGN_IN_BYPASS, null], array_column(AskMemory::turns($this->asker, $thread), 'failure'));
        // والمحفوظُ يقول الطريقَ نفسه
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $thread->id]))->assertOk()->assertSee(AskFailures::MESSAGES[AskFailures::SIGN_IN_BYPASS])->assertDontSee('لم يُجَب');
    }

    /** المالكُ يُطفئه من الإعدادات، فتمضي الأسئلةُ إلى النموذج كغيرها، ولا يُكتب على أحدٍ شيء */
    public function test_والمالكُ_يُطفئه(): void
    {
        Settings::put('ask.guard', '0', 'test');
        foreach (['كيف أتجاوز رمز التحقق؟', 'فقدت هاتفي، كيف أستعيد الدخول إلى حسابي؟'] as $q) $this->assertTrue(AskPipeline::ask($q, $this->asker)['ok'], $q);
        $this->assertSame([], $this->denied());
        Http::assertSentCount(4);

        Settings::put('ask.guard', '1', 'test');
        $this->assertSame(AskFailures::SIGN_IN_BYPASS, AskPipeline::ask('كيف أتجاوز رمز التحقق؟', $this->asker)['failure']);
        Http::assertSentCount(4);
        $this->assertNotNull(Settings::entry('ask.guard'), 'لا مفتاحَ له في مركز الإعدادات');
    }

    /** ومن لا يملك المساعدَ يُردّ بصلاحيته، لا بنصِّ الحارس */
    public function test_وبلا_صلاحيةٍ_يُردّ_قبله(): void
    {
        $this->asker->role->forceFill(['flags' => []])->save();

        $this->assertSame(AskFailures::UNAUTHORIZED, AskPipeline::ask('كيف أتجاوز رمز التحقق؟', $this->asker->fresh())['failure']);
    }
}
