<?php

namespace Tests\Feature\AiHub;

use App\Models\AiBenchmarkRun;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Benchmark\Advice;
use App\Support\Ai\Benchmark\Runs;

/** شاشةُ القياس (C-054): تُقرأ بباب الكلفة، وكلُّ فعلٍ فيها للمالك وحدَه بهويّةٍ طازجة */
class BenchmarkScreenTest extends BenchmarkCase
{
    private function actor(array $flags): User
    {
        $role = Role::create(['name' => 'دور ' . implode('-', array_keys($flags)), 'scope' => 'all', 'flags' => $flags, 'matrix' => []]);

        return User::create(['name' => 'زميل', 'email' => 'a' . count(Role::all()) . '@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private function fresh(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->from(route('ai.benchmark'));
    }

    public function test_من_يراها_ومن_لا_يراها(): void
    {
        $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $this->get(route('ai.benchmark'))->assertRedirect();
        foreach ([$this->employee, $this->actor(['aiView' => 1])] as $no) $this->actingAs($no)->get(route('ai.benchmark'))->assertForbidden();

        $cost = $this->actor(['aiView' => 1, 'finAnalytics' => 1]);
        $html = $this->actingAs($cost)->get(route('ai.benchmark'))->assertOk()->assertSee('النموذج الثاني')->assertSee('95٪')->getContent();
        foreach (['ai.benchmark.store', 'ai.benchmark.accept'] as $r) $this->assertStringNotContainsString('action="' . route($r, $r === 'ai.benchmark.store' ? [] : AiBenchmarkRun::query()->firstOrFail()) . '"', $html);
    }

    public function test_لا_يفعل_غيرُ_المالكِ_شيئاً(): void
    {
        $run = $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $digest = (string) Advice::of($run)['digest'];
        $open = $this->begin();
        foreach ([$this->employee, $this->actor(['aiAdmin' => 1, 'aiView' => 1, 'finAnalytics' => 1])] as $no) {
            $this->actingAs($no);
            $this->fresh()->post(route('ai.benchmark.store'), ['models' => [$this->first->id], 'budget' => '1'])->assertForbidden();
            $this->fresh()->post(route('ai.benchmark.raise', $open), ['budget' => '9'])->assertForbidden();
            $this->fresh()->post(route('ai.benchmark.stop', $open))->assertForbidden();
            $this->fresh()->post(route('ai.benchmark.accept', $run), ['digest' => $digest])->assertForbidden();
        }
        $this->assertSame(['running', self::DOLLAR], [$open->fresh()->state, $open->fresh()->budget_micro]);
        $this->assertSame(['fake-chat', 'second-chat'], $this->chain());
        $this->assertSame(2, AiBenchmarkRun::query()->count());
    }

    public function test_وكلُّ_فعلٍ_بهويّةٍ_طازجة(): void
    {
        $this->hubSetting('security.stepup_credentials', '1');
        $run = $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $digest = (string) Advice::of($run)['digest'];
        $this->actingAs($this->owner);

        $this->post(route('ai.benchmark.store'), ['models' => [$this->first->id], 'budget' => '1'])->assertRedirectContains('step');
        $this->post(route('ai.benchmark.accept', $run), ['digest' => $digest])->assertRedirectContains('step');
        $this->assertSame([1, ['fake-chat', 'second-chat']], [AiBenchmarkRun::query()->count(), $this->chain()]);

        $open = $this->begin();
        $this->post(route('ai.benchmark.raise', $open), ['budget' => '9'])->assertRedirectContains('step');
        $this->post(route('ai.benchmark.stop', $open))->assertRedirectContains('step');
        $this->assertSame(['running', self::DOLLAR], [$open->fresh()->state, $open->fresh()->budget_micro]);
    }

    public function test_المالكُ_يبدأ_ويرفع_ويوقف(): void
    {
        $this->actingAs($this->owner);
        $this->get(route('ai.benchmark'))->assertOk()->assertSee('لم يُقَس نموذج بعد')->assertSee('ولا يُرسل شيء من بيانات العمل')
            ->assertSee('النموذج الأول')->assertSee('النموذج الثاني')->assertSee('تقدير الأسئلة كلها');

        foreach ([['budget' => '1'], ['models' => [$this->first->id]], ['models' => [$this->first->id], 'budget' => 'كثير'], ['models' => [$this->first->id], 'budget' => '-1'], ['models' => [$this->first->id], 'budget' => '0'], ['models' => 'x', 'budget' => ['1']]] as $bad) {
            $this->fresh()->post(route('ai.benchmark.store'), $bad)->assertRedirect(route('ai.benchmark'))->assertSessionHasErrors();
        }
        $this->assertSame(0, AiBenchmarkRun::query()->count());

        $this->fresh()->post(route('ai.benchmark.store'), ['models' => [$this->first->id, $this->second->id], 'budget' => '٠٫٠١'])->assertRedirect(route('ai.benchmark'))->assertSessionHasNoErrors();
        $run = Runs::open();
        $this->assertSame([10_000, $this->owner->id], [$run->budget_micro, $run->started_by]);
        $this->get(route('ai.benchmark'))->assertOk()->assertSee('يعمل')->assertSee('0 من 80')->assertDontSee('ابدأ القياس')->assertSee('أوقف القياس');

        $this->untilItStops($run);
        $this->get(route('ai.benchmark'))->assertOk()->assertSee('توقف عند الميزانية')->assertSee('ارفعها ليُكمل من حيث وقف');

        $this->fresh()->post(route('ai.benchmark.raise', $run), ['budget' => '0.005'])->assertSessionHasErrors('budget');
        $this->fresh()->post(route('ai.benchmark.raise', $run), ['budget' => '1.5'])->assertSessionHasNoErrors();
        $this->assertSame(['running', 1_500_000], [$run->fresh()->state, $run->fresh()->budget_micro]);

        $this->fresh()->post(route('ai.benchmark.stop', $run))->assertSessionHas('ok');
        $this->get(route('ai.benchmark'))->assertOk()->assertSee('أُوقف')->assertSee('ابدأ القياس');
    }

    /** نبضُ محادثةٍ مفتوحةٍ لا يملأ حدَّه: كلٌّ بعدّاده */
    public function test_ولا_يردّ_البدءَ_نبضُ_محادثةٍ_مفتوحة(): void
    {
        $this->actingAs($this->owner);
        for ($i = 0; $i < 10; $i++) $this->get(route('dm.since', $this->employee->id))->assertOk();
        $this->fresh()->post(route('ai.benchmark.store'), ['models' => [$this->first->id], 'budget' => '1'])->assertRedirect(route('ai.benchmark'))->assertSessionHasNoErrors();
        foreach (range(1, 9) as $i) $this->fresh()->post(route('ai.benchmark.stop', AiBenchmarkRun::query()->firstOrFail()))->assertRedirect();
        $this->fresh()->post(route('ai.benchmark.stop', AiBenchmarkRun::query()->firstOrFail()))->assertStatus(429);
    }

    public function test_النتيجةُ_والاقتراحُ_وقبولُه_من_الشاشة(): void
    {
        $this->actingAs($this->owner);
        $run = $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $run->cases()->where('model_id', $this->first->id)->where('question', 'late_total')->reorder()->update(['state' => 'failed', 'failure' => 'cut_off']);

        $html = $this->get(route('ai.benchmark'))->assertOk()
            ->assertSee('اقتراح: النموذج الثاني أولاً في سلسلة «اسأل Hub» بدل النموذج الأول')->assertSee('95٪')->assertSee('الأول الآن')
            ->assertSee('كم مهمة عندنا؟')->assertSee('انقطع السؤال مراراً')->getContent();
        $this->assertDoesNotMatchRegularExpression('/\son(click|submit|change)=/i', (string) preg_replace('/^.*?<main/s', '<main', $html));
        $this->assertSame(1, preg_match('/name="digest" value="([0-9a-f]{64})"/', $html, $m));

        $this->fresh()->post(route('ai.benchmark.accept', $run), ['digest' => 'x'])->assertSessionHasErrors('digest');
        $this->assertSame(['fake-chat', 'second-chat'], $this->chain());
        $this->fresh()->post(route('ai.benchmark.accept', $run), ['digest' => $m[1]])->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->assertSame(['second-chat', 'fake-chat'], $this->chain());
        $this->get(route('ai.benchmark'))->assertOk()->assertSee('لا اقتراح')->assertDontSee('name="digest"', false);
    }

    public function test_قياسٌ_أقدمُ_يُقرأ_ولا_يُبنى_عليه(): void
    {
        $this->actingAs($this->owner);
        $old = $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $old->forceFill(['created_at' => now()->subDays(3)])->save();
        $digest = (string) Advice::of($old)['digest'];
        $this->finished([$this->first->id => [36, 40, 1000], $this->second->id => [36, 40, 1000]]);

        $this->get(route('ai.benchmark', ['run' => $old->id]))->assertOk()->assertSee('50٪')->assertDontSee('اقتراح: ');
        $this->fresh()->post(route('ai.benchmark.accept', $old), ['digest' => $digest])->assertStatus(409);
        $this->assertSame(['fake-chat', 'second-chat'], $this->chain());
        $this->get(route('ai.benchmark', ['run' => 'x']))->assertNotFound();
        $this->get(route('ai.benchmark', ['run' => ['x']]))->assertOk();
    }
}
