<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiUsageEvent;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Center\AiDiagnostics;
use App\Support\Ai\Center\AiOverview;
use App\Support\Ai\Gateway\AiBreaker;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Routing\AiRouting;
use App\Support\Ops\ConnectionProbe;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** (C-010) القاطعُ للبوّابة كلِّها: أربعةُ إخفاقات اتصال في 120 ثانية، ثم تجربةٌ واحدة بعد 60 ثانية */
class AiBreakerTest extends AiGuardCase
{
    private const DEAD = 'cURL error 7: Failed to connect to 127.0.0.1 port 4000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
    }

    private function dead(string $why = self::DEAD): void
    {
        $this->answers(fn () => throw new ConnectionException($why));
    }

    private function alive(): void
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('تم', LiteLlmFixtures::usage())));
    }

    /** نداءٌ واحدٌ بلا إعادة. @return array{ok: bool, code?: string} */
    private function oneCall(): array
    {
        return $this->say($this->trip('audit', 1));
    }

    private function fall(int $times = AiBreaker::FAILURES, string $why = self::DEAD): void
    {
        $this->dead($why);
        for ($i = 0; $i < $times; $i++) $this->oneCall();
    }

    /** @return array<string, int> */
    private function audits(): array
    {
        return DB::table('audits')->whereIn('action', [AiBreaker::OPENED, AiBreaker::CLOSED])->orderBy('id')->pluck('action')->countBy()->all();
    }

    public function test_أربعةُ_إخفاقاتٍ_ثم_يُرَدّ_الخامسُ_فوراً_بلا_نداء_ولا_صفّ(): void
    {
        $this->dead();
        $codes = [];
        for ($i = 0; $i < 4; $i++) $codes[] = $this->oneCall()['code'];
        $this->assertSame([AskFailures::GATEWAY_FAILURE, AskFailures::GATEWAY_FAILURE, AskFailures::GATEWAY_FAILURE, AskFailures::GATEWAY_PAUSED], $codes);
        $this->assertCount(4, $this->sent);
        $rows = AiUsageEvent::query()->count();

        $this->alive();
        $this->travel(59)->seconds();
        $gc = $this->trip('audit');
        $this->assertSame(['ok' => false, 'code' => AskFailures::GATEWAY_PAUSED], $this->say($gc));
        Http::assertNothingSent();
        $this->assertSame([$rows, 4], [AiUsageEvent::query()->count(), $rows], 'لا محاولةَ فلا صفَّ ولا حجز');
        $this->assertTrue($gc->stopsBatch(AskFailures::GATEWAY_PAUSED), 'وتقف الجولةُ المجدولة');
        $this->assertStringEndsWith('نجرّبها ثانيةً بعد ثانية واحدة.', AskFailures::message(AskFailures::GATEWAY_PAUSED));
        $this->assertSame([AiBreaker::OPENED => 1], $this->audits());
    }

    public function test_بعد_دقيقةٍ_نداءٌ_واحدٌ_يجرّبها_ونجاحُه_يفتح_للجميع(): void
    {
        $this->fall();
        $this->travel(60)->seconds();
        $meanwhile = null;
        $this->answers(function ($req, int $n) use (&$meanwhile) {
            if ($n === 1) $meanwhile = [$this->oneCall(), AskFailures::message(AskFailures::GATEWAY_PAUSED)];

            return Http::response(LiteLlmFixtures::answer('تم', LiteLlmFixtures::usage()));
        });

        $this->assertTrue($this->oneCall()['ok']);
        $this->assertSame(AskFailures::GATEWAY_PAUSED, $meanwhile[0]['code'], 'والتجربةُ جاريةٌ لا يمرّ معها ثانٍ');
        $this->assertStringContainsString('نجرّبها الآن بنداءٍ واحد', $meanwhile[1]);
        $this->assertCount(1, $this->sent);

        $this->assertTrue($this->oneCall()['ok']);
        $this->assertNull(AiBreaker::nextAt());
        $this->assertSame([AiBreaker::OPENED => 1, AiBreaker::CLOSED => 1], $this->audits());
    }

    public function test_تجربةٌ_تفشل_تمدّ_دقيقةً_أخرى_بلا_قيدٍ_جديد(): void
    {
        $this->fall();
        $this->travel(75)->seconds();
        $this->dead();
        $this->assertSame(AskFailures::GATEWAY_PAUSED, $this->say($this->trip('audit', 9))['code']);
        $this->assertCount(1, $this->sent, 'لا إعادةَ ولا احتياطَ بعد تجربةٍ فاشلة');

        $this->alive();
        $this->travel(59)->seconds();
        $this->assertFalse($this->oneCall()['ok']);
        $this->travel(1)->seconds();
        $this->assertTrue($this->oneCall()['ok']);
        $this->assertSame([AiBreaker::OPENED => 1, AiBreaker::CLOSED => 1], $this->audits());
    }

    /** قرآ الصفَّ معاً وكلاهما يراها حرّة: الحجزُ لأوّلِ من يكتب. (والسباقُ الحقيقيُّ بأربع عمليات في AiBreakerRaceTest) */
    public function test_اثنان_في_اللحظة_نفسِها_يمرّ_أحدهما(): void
    {
        $this->fall();
        $this->travel(60)->seconds();
        $other = null;
        DB::beforeExecuting(function (string $sql) use (&$other) {
            if ($other !== null || ! str_starts_with($sql, 'update') || ! str_contains($sql, 'ai_breakers')) return;
            $other = [];
            $other = AiBreaker::enter();
        });
        $mine = AiBreaker::enter();
        $this->assertSame([true, false], [$other['pass'], $mine['pass']]);
    }

    /** عمليةٌ ماتت وفي يدها التجربة لا تحبس البوّابة */
    public function test_تجربةٌ_لم_تعد_تُعاد_لمن_بعدها(): void
    {
        $this->fall();
        $this->travel(60)->seconds();
        $this->assertNotNull(AiBreaker::enter()['trial']);
        $this->alive();
        $this->travel(59)->seconds();
        $this->assertFalse($this->oneCall()['ok']);
        $this->travel(1)->seconds();
        $this->assertTrue($this->oneCall()['ok']);
    }

    /** رفضٌ من الميزانية بعد أن حُجزت التجربة: لم يخرج نداء، فالذي بعده يجرّب */
    public function test_تجربةٌ_رفضتها_الميزانيةُ_لا_تُحسب(): void
    {
        $this->fall();
        $this->travel(60)->seconds();
        $this->alive();
        $b = \App\Models\AiBudget::create(['key' => 'b-guard', 'label' => 'سقف', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 1, 'enforce' => true, 'enabled' => true]);
        $this->assertSame(AskFailures::BUDGET_EXCEEDED, $this->oneCall()['code']);
        $b->delete();
        $this->assertTrue($this->oneCall()['ok']);
    }

    /** ردٌّ بخطأٍ ردّ: البوّابةُ حيّة، ويُمحى ما قبله */
    public function test_ردُّ_4xx_وعطلُ_المزوّد_ليسا_إخفاقَ_اتصال(): void
    {
        foreach ([[400, 'bad request'], [401, 'invalid key'], [429, 'slow down'], [503, 'litellm.ServiceUnavailableError: down'], [500, 'litellm.Timeout: took too long']] as [$status, $msg]) {
            $this->fall(3);
            $this->answers(fn () => Http::response(['error' => ['message' => $msg]], $status));
            for ($i = 0; $i < 5; $i++) $this->assertNotSame(AskFailures::GATEWAY_PAUSED, $this->oneCall()['code'], "{$status} {$msg}");
            \Illuminate\Support\Facades\Cache::flush();
            $this->fall(1);
            $this->assertNull(AiBreaker::nextAt(), "{$status} {$msg} لم يمحُ ما قبله");
            $this->alive();
            $this->oneCall();
        }
        $this->assertSame([], $this->audits());
    }

    /** وخطأُ من يقف أمامها إخفاقُ اتصالٍ بها */
    public function test_خطأُ_البوّابة_نفسِها_يُحسب(): void
    {
        $this->answers(fn () => Http::response('<html>502 Bad Gateway</html>', 502));
        for ($i = 0; $i < 4; $i++) $this->oneCall();
        $this->assertNotNull(AiBreaker::nextAt());
    }

    public function test_النافذةُ_منزلقة(): void
    {
        $this->fall(3);
        $this->travel(121)->seconds();
        $this->fall(3);
        $this->assertNull(AiBreaker::nextAt(), 'ثلاثةٌ خرجت من النافذة');
        $this->travel(119)->seconds();
        $this->fall(1);
        $this->assertNotNull(AiBreaker::nextAt());
    }

    public function test_إعدادٌ_جديدٌ_للبوّابة_يبدأ_سليماً(): void
    {
        $this->fall();
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4001', 'test');
        $this->alive();
        $this->assertTrue($this->oneCall()['ok']);
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        $this->assertSame(AskFailures::GATEWAY_PAUSED, $this->oneCall()['code']);
    }

    /** بوّابةٌ سقطت دقيقةً لا تترك مزوّداً سليماً مُستبعَداً عشراً. ومهلةُ الجواب تبقى على المزوّد كما كانت */
    public function test_سقوطُ_البوّابة_لا_يهدّئ_المزوّد(): void
    {
        $this->fall();
        $this->assertFalse(AiRouting::inCooldown((string) $this->first->id));

        $this->travel(60)->seconds();
        $this->alive();
        $this->oneCall();
        $this->fall(3, 'cURL error 28: Connection timed out after 3001 milliseconds');
        $this->assertFalse(AiRouting::inCooldown((string) $this->first->id));
        $this->assertSame(['released'], AiUsageEvent::query()->where('status', '!=', 'ok')->distinct()->pluck('status')->all(), 'مهلةُ وصلٍ: لم يخرج شيءٌ فلا كلفة');

        $this->alive();
        $this->oneCall();
        $this->fall(3, 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received');
        $this->assertTrue(AiRouting::inCooldown((string) $this->first->id));
    }

    /** لا يُعرف من أبطأ: البوّابةُ أم مزوّدٌ خلفها. فلا يقف لأجلها غيرُه، ولا تمحو ما قبلها، ولا تمدّ توقّفاً */
    public function test_مهلةُ_الجواب_ليست_إخفاقَ_اتصال(): void
    {
        $slow = 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received';
        for ($i = 0; $i < 6; $i++) {
            $this->fall(1, $slow);
            $this->assertCount(1, $this->sent);
            \Illuminate\Support\Facades\Cache::flush();
        }
        $this->assertNull(AiBreaker::nextAt());

        $this->fall(3);
        $this->fall(1, $slow);
        $this->fall(1);
        $this->assertNotNull(AiBreaker::nextAt());

        $this->travel(60)->seconds();
        $this->fall(1, $slow);
        $this->assertCount(1, $this->sent, 'تجربةٌ خرجت وأبطأ جوابُها');
        $this->alive();
        $this->assertTrue($this->oneCall()['ok'], 'والذي بعدها يجرّب فوراً');
        $this->assertNull(AiBreaker::nextAt());
    }

    public function test_الأبوابُ_الأربعة_تقف_كلُّها_وفحصُ_الاتصال_يعيدها(): void
    {
        $model = AiModel::query()->where('litellm_model_name', 'hub-first')->sole();
        $doors = [
            'call' => fn () => $this->oneCall()['ok'],
            'embed' => fn () => $this->trip('audit')->embed(['نص'], 2)['ok'],
            'probe' => fn () => GovernedCompletion::probe($model, ['messages' => [['role' => 'user', 'content' => 'ok']]], 5, fn () => null)['blocked'] === null,
            'testCredential' => fn () => GovernedCompletion::testCredential($model, ['model' => 'fake/x'], 'chat')['blocked'] === null,
        ];
        $this->fall();
        $this->alive();
        $rows = AiUsageEvent::query()->count();
        foreach ($doors as $name => $door) $this->assertFalse($door(), $name);
        $this->assertSame([[], $rows], [$this->sent, AiUsageEvent::query()->count()]);
        $this->assertStringContainsString('نجرّبها ثانيةً بعد 60 ثانية', (string) GovernedCompletion::probe($model, [], 5, fn () => null)['blocked']);

        $this->answers(fn () => Http::response(['data' => []]));
        $this->assertTrue(ConnectionProbe::litellm()['up'], 'والفحصُ المجّانيُّ لا يُمنع');
        $this->alive();
        foreach ($doors as $name => $door) $this->assertTrue($door(), $name);
    }

    /** تجربةٌ بفحصٍ من مركز الذكاء تُسمع كغيرها */
    public function test_نداءُ_الفاحص_يُحسب_ويُجرِّب(): void
    {
        $model = AiModel::query()->where('litellm_model_name', 'hub-first')->sole();
        $probe = fn () => GovernedCompletion::probe($model, ['messages' => [['role' => 'user', 'content' => 'ok']]], 5, fn () => null);
        $this->dead();
        for ($i = 0; $i < 4; $i++) $probe();
        $this->assertNotNull(AiBreaker::nextAt());
        $this->travel(60)->seconds();
        $this->alive();
        $this->assertNull($probe()['blocked']);
        $this->assertNull(AiBreaker::nextAt());
    }

    public function test_بوّابةٌ_غيرُ_مهيّأة_ليست_ساقطة(): void
    {
        Settings::put('ai.gateway_url', 'http://169.254.169.254', 'test');
        for ($i = 0; $i < 6; $i++) $this->oneCall();
        $this->assertNull(AiBreaker::nextAt());
        $this->assertSame([], $this->sent);
    }

    public function test_مركزُ_الذكاء_يقول_توقّف_ومتى_يعود(): void
    {
        $this->assertNotContains('توقّف الإرسالُ إلى البوّابة', array_column(AiOverview::attention(), 'title'));
        $answers = fn (): bool => collect(AiOverview::acceptancePath())->firstWhere('key', 'Ask')['done'];
        $this->assertTrue($answers());
        $this->fall();
        $item = collect(AiOverview::attention())->firstWhere('title', 'توقّف الإرسالُ إلى البوّابة');
        $this->assertSame(['blocker', 'لم تردّ 4 مرّات في 120 ثانية. نجرّبها ثانيةً بعد 60 ثانية.'], [$item['severity'], $item['why']]);
        $link = collect(AiDiagnostics::chain())->firstWhere('key', 'gateway');
        $this->assertSame(['broken', $item['why']], [$link['state'], $link['why']]);
        // ولا يقول رأسُ الصفحة «يعمل» والطلباتُ تُرَدّ
        $this->assertSame('PAUSED', AiOverview::snapshot()['status']);
        $this->assertSame('ai.settings', AiOverview::snapshot()['next']['route']);
        $this->assertFalse($answers(), '«حيٌّ ويُجيب» لا تُقال الآن');
        $this->actingAs($this->owner)->get(route('ai.index'))->assertOk()->assertSee('توقّف الإرسالُ إلى البوّابة')
            ->assertSee('<h3>توقّف الإرسالُ مؤقّتاً</h3>', false)->assertDontSee('كلُّ شيءٍ جاهز');
    }

    /** عطلٌ في العدّ نفسِه لا يُسقط تسويةَ نداءٍ وقع */
    public function test_عطلُ_العدّ_لا_يُسقط_الجواب(): void
    {
        $this->fall(1);
        $this->alive();
        DB::beforeExecuting(function (string $sql) {
            if (str_starts_with($sql, 'update') && str_contains($sql, 'ai_breakers')) throw new \RuntimeException('قفلٌ لم يُنَل');
        });
        $this->assertTrue($this->oneCall()['ok']);
        $this->assertSame('ok', (string) AiUsageEvent::query()->orderByDesc('created_at')->orderByDesc('id')->where('status', 'ok')->value('status'));
        $this->assertSame(0, AiUsageEvent::query()->where('status', 'held')->count());
        $this->assertSame(AiGateway::fingerprint(), DB::table('ai_breakers')->value('id'));
    }
}
