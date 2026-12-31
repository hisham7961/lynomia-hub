<?php

namespace Tests\Feature\AiHub;

use App\Models\AiBenchmarkCase;
use App\Models\AiBenchmarkRun;
use App\Models\AiUsageEvent;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Benchmark\Questions;
use App\Support\Ai\Benchmark\Runs;
use App\Support\Platform\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** جولةُ القياس (C-054): لا تبدأ بلا مالك، وتقف عند ميزانيّتِها وتكمل بعدها، ولا يُحسب على نموذجٍ عطلٌ حوله */
class BenchmarkRunsTest extends BenchmarkCase
{
    public function test_لا_شيءَ_يقع_قبل_أن_يبدأه_المالك(): void
    {
        $this->artisan('hub:ai-benchmark')->assertSuccessful();

        $this->assertSame([], $this->sent);
        $this->assertSame(0, AiBenchmarkRun::query()->count());
        $this->assertCount(1, collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'hub:ai-benchmark')));
    }

    public function test_يسأل_كلَّ_نموذجٍ_الأسئلةَ_نفسَها_على_دفعاتٍ_ولا_يرسل_بياناتِ_العمل(): void
    {
        $run = $this->begin();
        $all = count(Questions::ALL) * 2;
        $this->assertSame($all, $run->cases()->count());

        $this->artisan('hub:ai-benchmark')->assertSuccessful();
        $this->assertSame(Runs::PER_PASS, $run->cases()->where('state', 'asked')->count());
        // السؤالُ الواحدُ على النموذجين قبل الذي بعده: ما وقف في منتصفه يُقارَن
        $this->assertSame([5, 5], [$run->cases()->where('model_id', $this->first->id)->where('state', 'asked')->count(), $run->cases()->where('model_id', $this->second->id)->where('state', 'asked')->count()]);

        $run = $this->untilItStops($run);
        $this->assertSame(['done', null, null], [$run->state, $run->why, $run->open_slot]);
        $this->assertNotNull($run->finished_at);
        $missed = $run->cases()->where(fn ($q) => $q->where('passed', false)->orWhereNull('passed'))->get()->map(fn (AiBenchmarkCase $c) => $c->question . ' ' . $c->failure . json_encode($c->verdict))->all();
        $this->assertSame([], $missed);

        $sent = collect($this->sent);
        $this->assertCount($all * 2, $sent);
        $this->assertSame(['fake-chat' => $all, 'second-chat' => $all], $sent->countBy('model')->sortKeys()->all());
        foreach ($sent as $body) {
            $text = json_encode($body, JSON_UNESCAPED_UNICODE);
            foreach (['771234', '889977', 'شركةُ ألِف', $this->owner->name, $this->owner->email, 'hub_semantic', 'hub_waiting'] as $real) $this->assertStringNotContainsString($real, $text);
        }

        // ودفترُ الاستهلاك هو الحساب: لكلِّ نداءٍ صفٌّ باسم القياسِ وجولتِه وسؤالِه
        $rows = AiUsageEvent::query()->where('correlation', $run->id);
        $this->assertSame($all * 2, (clone $rows)->where('feature', 'benchmark')->count());
        $this->assertSame([], array_diff((clone $rows)->pluck('request_id')->unique()->all(), $run->cases()->pluck('id')->all()));
        $this->assertSame((int) (clone $rows)->sum('cost_micro'), (int) $run->cases()->sum('cost_micro'));
        $this->assertGreaterThan(0, Runs::spent($run));
        // وبعد أن تُمحى صفوفُ الدفتر بمدّتها يبقى ما أُنفق معروفاً
        $this->assertSame(Runs::spent($run), $run->spent_micro);
        $this->assertDatabaseMissing('audits', ['action' => \App\Support\Ai\Ask\AskAudit::ACTION_ASKED]);
        $this->assertDatabaseHas('audits', ['action' => Runs::STARTED]);

        Runs::tick();
        $this->assertCount($all * 2, $this->sent);
    }

    public function test_يقف_عند_ميزانيّتِه_قبل_النداء_ويكمل_من_حيث_وقف_بعد_رفعِها(): void
    {
        $run = $this->begin(12_000);
        $run = $this->untilItStops($run);
        $this->assertSame('budget', $run->state);
        $this->assertNotNull($run->why);
        $asked = $run->cases()->where('state', 'asked')->count();
        $this->assertGreaterThan(0, $asked);
        $this->assertGreaterThan(0, $run->cases()->where('state', 'waiting')->count());
        $this->assertLessThanOrEqual(12_000, Runs::spent($run));
        $this->assertSame([0], $run->cases()->where('state', 'waiting')->pluck('tries')->unique()->values()->all(), 'ما أوقفته الميزانيّة ليس محاولة');

        $calls = count($this->sent);
        Runs::tick();
        $this->assertCount($calls, $this->sent, 'ما دامت الميزانيّة كما هي لا يُنادى أحد');

        $this->assertNotNull(Runs::raise($run, 12_000));
        $this->assertNotNull(Runs::raise($run, 5_000));
        $this->assertNull(Runs::raise($run, self::DOLLAR));
        $done = $run->cases()->where('state', 'asked')->pluck('id')->all();
        Runs::tick();
        $this->assertSame($asked + Runs::PER_PASS, $run->cases()->where('state', 'asked')->count());
        $this->assertSame([], array_diff($done, $run->cases()->where('state', 'asked')->pluck('id')->all()));
        $this->assertSame($asked + Runs::PER_PASS, $run->cases()->where('state', 'asked')->max('position') + 1, 'أكمل من حيث وقف');
        $this->assertDatabaseHas('audits', ['action' => Runs::RAISED]);
    }

    public function test_ميزانيّةٌ_رُفعت_والسؤالُ_في_منتصفِه_يُؤخذ_بها(): void
    {
        $run = $this->begin(models: [$this->first->id]);
        $one = $run->cases()->firstOrFail();
        $run->forceFill(['budget_micro' => 3_000])->save();   // يكفي نداءً واحداً (تقديرُه نحو 2900) ولا يكفي الثاني
        $tries = null;
        $this->says = function () use ($run, $one, &$tries): ?array {
            $tries ??= $one->fresh()->tries;
            Runs::raise($run, self::DOLLAR);

            return null;
        };
        Runs::tick(1);
        $this->assertSame(1, $tries, 'المحاولةُ تُكتب قبل النداءِ لا بعده');
        $this->assertSame(['asked', true, 1], [$one->fresh()->state, $one->fresh()->passed, $one->fresh()->tries]);
        $this->assertSame('running', $run->fresh()->state);
    }

    public function test_جوابٌ_خرج_بعد_أن_منعت_الميزانيّةُ_نداءً_لا_يُحكم_به(): void
    {
        $run = $this->begin(models: [$this->first->id]);
        $run->forceFill(['budget_micro' => 3_000])->save();
        // أجاب بلا قراءة، وإعادةُ السؤالِ عليه لا تكفيها الميزانيّة: لا يُقال إنّه أخطأ
        $this->says = fn () => [LiteLlmFixtures::answer('لا أستطيع رؤية المهام.', LiteLlmFixtures::usage()), 200];
        Runs::tick();
        $one = $run->cases()->firstOrFail();
        $this->assertCount(1, $this->sent);
        $this->assertSame(['waiting', 0, null, null], [$one->state, $one->tries, $one->passed, $one->failure]);
        $this->assertSame('budget', $run->fresh()->state);
    }

    public function test_ما_يمنع_البدء(): void
    {
        $free = $this->model('no-price', 'بلا سعر');
        $free->forceFill(['pricing' => []])->save();
        $deaf = $this->model('no-tools', 'بلا أدوات', false);
        $deaf->forceFill(['capabilities' => ['chat' => ['v' => true, 'src' => 'litellm'], 'tools' => ['v' => false, 'src' => 'litellm']]])->save();
        $off = $this->model('off', 'معطّل', false);
        $off->forceFill(['enabled' => false])->save();
        $more = array_map(fn (int $i) => $this->model('m' . $i, 'م' . $i, false)->id, [1, 2, 3]);

        $try = fn (array $ids, int $budget = self::DOLLAR) => Runs::start($this->owner, $ids, $budget);
        $this->assertStringContainsString('نموذجاً واحداً', (string) $try([]));
        $this->assertStringContainsString('نموذجاً واحداً', (string) $try([['x']]));
        $this->assertStringContainsString('أربعة نماذج', (string) $try([$this->first->id, $this->second->id, ...$more]));
        $this->assertStringContainsString('لم يعد متاحاً', (string) $try([$off->id]));
        $this->assertStringContainsString('لم يعد متاحاً', (string) $try(['00000000-0000-0000-0000-000000000000']));
        $this->assertStringContainsString('لا سعر معلوماً', (string) $try([$free->id]));
        $this->assertStringContainsString('بلا أدوات', (string) $try([$deaf->id]));
        $this->assertStringContainsString('أقل من كلفة سؤال', (string) $try([$this->first->id], 100));
        Settings::put('ai.enabled', '0', 'test');
        $this->assertStringContainsString('لا يبدأ القياس الآن', (string) $try([$this->first->id]));

        $this->assertSame(0, AiBenchmarkRun::query()->count());
        $this->assertSame([], $this->sent);
    }

    public function test_قياسٌ_واحدٌ_مفتوحٌ_في_كلِّ_وقت(): void
    {
        $run = $this->begin();
        $this->assertStringContainsString('قياس مفتوح', (string) Runs::start($this->owner, [$this->first->id], self::DOLLAR));
        $this->assertSame(1, AiBenchmarkRun::query()->count());
        $this->assertSame(count(Questions::ALL) * 2, AiBenchmarkCase::query()->count());

        // والقاعدةُ تمنعه لا الفحصُ وحدَه، والموقوفُ عند ميزانيّتِه ما زال مفتوحاً
        $run->forceFill(['state' => 'budget'])->save();
        $this->assertStringContainsString('قياس مفتوح', (string) Runs::start($this->owner, [$this->first->id], self::DOLLAR));

        $this->assertTrue(Runs::stop($run));
        $this->assertFalse(Runs::stop($run), 'ما انتهى لا يُوقف ثانيةً');
        $this->assertNull(Runs::start($this->owner, [$this->first->id], self::DOLLAR));
        $this->expectException(UniqueConstraintViolationException::class);
        AiBenchmarkRun::create(['questions_version' => 'x', 'budget_micro' => 1, 'state' => 'running', 'open_slot' => 1]);
    }

    public function test_خطأُ_النموذجِ_يُحسب_عليه_وعطلُ_ما_حولَه_يُعاد_ثم_يخرج_من_المقارنة(): void
    {
        $run = $this->begin(models: [$this->first->id]);
        $keys = array_keys(Questions::ALL);
        // الأوّلُ يجيب بلا قراءة، والثاني يخطئ العدد، والثالثُ تتعطّل البوّابةُ عنده
        $this->says = function (array $body) use ($keys): ?array {
            $at = array_search(BenchmarkOracle::key(trim(str_replace('سؤالُ المستخدم:', '', $body['messages'][1]['content']))), $keys, true);

            return match (true) {
                $at === 0 => [LiteLlmFixtures::answer('لا أستطيع رؤية المهام.', LiteLlmFixtures::usage()), 200],
                $at === 1 && collect($body['messages'])->contains('role', 'tool') => [LiteLlmFixtures::answer('العدد 9 [#1].', LiteLlmFixtures::usage()), 200],
                $at === 2 => [LiteLlmFixtures::error('litellm.BadRequestError: boom', 'invalid_request_error', 500), 500],
                default => null,
            };
        };
        $case = fn (int $i): AiBenchmarkCase => $run->cases()->where('question', $keys[$i])->firstOrFail();

        Runs::tick();
        $this->assertSame(['asked', false, AskFailures::NO_SERVER_READ], [$case(0)->state, $case(0)->passed, $case(0)->failure]);
        $this->assertSame(['asked', false], [$case(1)->state, $case(1)->passed]);
        $this->assertSame(['waiting', 1, null], [$case(2)->state, $case(2)->tries, $case(2)->passed]);
        $this->assertSame('waiting', $case(3)->state, 'والنموذجُ يرتاح إلى الدفعةِ التالية');
        $this->assertStringContainsString('النموذج الأول', (string) $run->fresh()->why);

        for ($i = 0; $i < 6 && $case(2)->state === 'waiting'; $i++) {
            $this->travel(11)->minutes();
            Runs::tick();
        }
        $this->assertSame(['failed', Runs::MAX_TRIES, null, AskFailures::PROVIDER_FAILURE], [$case(2)->state, $case(2)->tries, $case(2)->passed, $case(2)->failure]);

        $this->assertSame('done', $this->untilItStops($run)->state);
        $t = \App\Support\Ai\Benchmark\Tally::of($run->cases()->with('model')->get())[$this->first->id];
        $this->assertSame([1, count($keys) - 1, count($keys) - 3], [$t['failed'], $t['right']['of'], $t['right']['passed']]);
    }

    public function test_مزوّدٌ_في_تهدئةٍ_لا_يُنادى_ولا_تُحسب_عليه_محاولة(): void
    {
        $run = $this->begin();
        \Illuminate\Support\Facades\Cache::put('ai.cool.' . $this->first->provider_id, true, now()->addMinutes(10));
        $this->assertTrue(\App\Support\Ai\Routing\AiRouting::inCooldown((string) $this->first->provider_id));

        Runs::tick();

        $this->assertSame(0, collect($this->sent)->where('model', 'fake-chat')->count());
        $this->assertSame(0, $run->cases()->where('model_id', $this->first->id)->max('tries'));
        $this->assertGreaterThan(0, $run->cases()->where('model_id', $this->second->id)->where('state', 'asked')->count(), 'والآخرُ يكمل');

        // ولا آخرَ معه: تقول الشاشةُ ما ينتظره
        Runs::stop($run);
        $alone = $this->begin(models: [$this->first->id]);
        Runs::tick();
        $this->assertSame('running', $alone->fresh()->state);
        $this->assertStringContainsString('النموذج الأول في تهدئة', (string) $alone->fresh()->why);
    }

    public function test_ما_لم_يُرسل_ليس_محاولة(): void
    {
        $rule = \App\Models\AiPolicyRule::create(['key' => 'no-tools', 'label' => 'بلا أدوات', 'effect' => 'allow', 'scope_type' => 'global', 'allow_tools' => false, 'enabled' => true]);
        $run = $this->begin(models: [$this->first->id]);
        for ($i = 0; $i <= Runs::MAX_TRIES; $i++) Runs::tick();
        $this->assertSame([[], 0, count(Questions::ALL)], [$this->sent, $run->cases()->max('tries'), $run->cases()->where('state', 'waiting')->count()]);
        $this->assertStringContainsString(AskFailures::message(AskFailures::POLICY_DENIED), (string) $run->fresh()->why);

        $rule->delete();
        Runs::tick();
        $this->assertSame(Runs::PER_PASS, $run->cases()->where('state', 'asked')->count());
    }

    public function test_ما_ينتظر_إصلاحاً_لا_يُحسب_محاولة(): void
    {
        $run = $this->begin(models: [$this->first->id]);
        $this->says = fn () => [LiteLlmFixtures::error('litellm.RateLimitError: You exceeded your current quota, please check your plan and billing details', 'insufficient_quota', 429), 429];
        Runs::tick();
        $first = $run->cases()->firstOrFail();
        $this->assertSame(['waiting', 0], [$first->state, $first->tries]);
        $this->assertCount(1, $this->sent, 'ونموذجٌ تعثّر لا يُسأل ثانيةً في دفعتِه');
        $this->assertStringContainsString(AskFailures::message(AskFailures::PROVIDER_CREDITS), (string) $run->fresh()->why);

        // والذكاءُ يُطفأ في الأثناء: يقف بسببِه ثم يكمل حين يعود
        $sent = count($this->sent);
        Settings::put('ai.enabled', '0', 'test');
        Runs::tick();
        $this->assertCount($sent, $this->sent);
        $this->assertSame('running', $run->fresh()->state);
        $this->assertStringContainsString('يُكمَل حين يعود', (string) $run->fresh()->why);

        Settings::put('ai.enabled', '1', 'test');
        $this->says = null;
        $this->travel(11)->minutes();
        Runs::tick();
        $this->assertSame(Runs::PER_PASS, $run->cases()->where('state', 'asked')->count());
        $this->assertNull($run->fresh()->why);
    }

    public function test_لا_يُستعاض_عن_النموذجِ_المقيس_بآخر(): void
    {
        $this->begin(models: [$this->first->id]);
        $this->says = fn () => [LiteLlmFixtures::providerDown(), 503];
        Runs::tick();
        $this->assertSame(['fake-chat'], collect($this->sent)->pluck('model')->unique()->values()->all());
    }

    public function test_الإيقافُ_يسري_في_منتصفِ_الدفعة(): void
    {
        $run = $this->begin();
        $this->says = function () use ($run): ?array {
            if (count($this->sent) === 5) Runs::stop($run);

            return null;
        };
        Runs::tick();
        $this->assertCount(6, $this->sent, 'يكتمل السؤالُ الذي بدأ ولا يبدأ غيرُه');
        $this->assertSame('stopped', $run->fresh()->state);
        $this->assertNull($run->fresh()->open_slot);
        $this->assertDatabaseHas('audits', ['action' => Runs::STOPPED]);
        $this->assertNotNull(Runs::raise($run, 5 * self::DOLLAR), 'وما أُوقف لا تُرفع ميزانيّتُه');
        $this->assertSame('stopped', $run->fresh()->state);
    }

    public function test_يقف_حين_يتغيّر_ما_بُني_عليه(): void
    {
        $was = $this->begin();
        $was->forceFill(['questions_version' => 'قديمة'])->save();
        Runs::tick();
        $this->assertSame('stopped', $was->fresh()->state);
        $this->assertStringContainsString('تغيّرت أسئلة القياس', (string) $was->fresh()->why);

        $old = $this->begin();
        $this->travel(Runs::MAX_DAYS + 1)->days();
        $this->assertStringContainsString('أربعة أسابيع', (string) Runs::raise($old, 5 * self::DOLLAR));
        Runs::tick();
        $this->assertSame('stopped', $old->fresh()->state);

        $left = $this->begin();
        $this->owner->forceFill(['role_id' => $this->employee->role_id])->save();
        Runs::tick();
        $this->assertSame('stopped', $left->fresh()->state);
        $this->assertStringContainsString('لم يعد مالكاً', (string) $left->fresh()->why);

        $this->assertSame([], $this->sent);
    }

    public function test_حسابٌ_أُوقف_لا_يُنفَق_باسمِه(): void
    {
        $run = $this->begin();
        $this->owner->forceFill(['status' => 'موقوف'])->save();
        Runs::tick();
        $this->assertSame(['stopped', []], [$run->fresh()->state, $this->sent]);
    }

    public function test_نموذجٌ_حُذف_أو_تغيّر_أو_جُهل_سعرُه_يخرج_وحدَه(): void
    {
        $third = $this->model('third-chat', 'النموذج الثالث');
        $fourth = $this->model('fourth-chat', 'النموذج الرابع');
        $run = $this->begin(models: [$this->first->id, $this->second->id, $third->id, $fourth->id]);
        $this->first->delete();
        $this->second->forceFill(['upstream_model' => 'other/model'])->save();
        $third->forceFill(['pricing' => []])->save();

        $this->assertSame('done', $this->untilItStops($run)->state);
        $why = fn (string $id) => $run->cases()->where('model_id', $id)->get()->map(fn (AiBenchmarkCase $c) => $c->state . ' ' . $c->failure)->unique()->values()->all();
        $this->assertSame([['failed model_gone'], ['failed model_changed'], ['failed not_priced'], ['asked ']], [$why($this->first->id), $why($this->second->id), $why($third->id), $why($fourth->id)]);
        $this->assertSame(['fourth-chat'], collect($this->sent)->pluck('model')->unique()->values()->all());
        foreach (['model_gone', 'model_changed', 'not_priced', 'cut_off'] as $code) $this->assertNotSame(AskFailures::message('?'), Runs::failure($code));
    }

    public function test_سؤالٌ_انقطعت_عمليّتُه_مراراً_لا_يُعاد_بلا_نهاية(): void
    {
        $run = $this->begin(models: [$this->first->id]);
        $case = $run->cases()->firstOrFail();
        $case->forceFill(['tries' => Runs::MAX_TRIES])->save();
        Runs::tick();
        $this->assertSame(['failed', 'cut_off'], [$case->fresh()->state, $case->fresh()->failure]);
        $this->assertNotContains(Questions::ALL[$case->question]['q'], collect($this->sent)->map(fn (array $b) => trim(str_replace('سؤالُ المستخدم:', '', $b['messages'][1]['content'])))->all());
    }

    public function test_لا_دفعتان_معاً(): void
    {
        $run = $this->begin();
        $lock = \Illuminate\Support\Facades\Cache::lock('ai-benchmark', 60);
        $this->assertTrue($lock->get());
        $this->assertSame([0, []], [Runs::tick(), $this->sent]);
        $lock->release();
        $this->assertSame(Runs::PER_PASS, Runs::tick());
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock('ai-benchmark', 60)->get(), 'والقفلُ يُفكّ بعد الدفعة');
        $this->assertSame('running', $run->fresh()->state);
    }

    public function test_دفعةٌ_بلغت_وقتَها_لا_تبدأ_سؤالاً_جديداً(): void
    {
        $run = $this->begin();
        $this->assertSame(0, Runs::tick(0));
        $this->assertSame([[], 'running'], [$this->sent, $run->fresh()->state]);
    }
}
