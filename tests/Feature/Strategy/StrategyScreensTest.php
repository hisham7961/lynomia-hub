<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Insights\Strategy\PlanDesk;
use Tests\TestCase;

/** من أوّل شاشةٍ إلى آخرها بما يضغطه الناس: بدايةٌ وكتابةٌ واعتمادٌ ومشروعٌ ومراجعةٌ وقرارٌ ونسخةٌ ثانية */
class StrategyScreensTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    private function send(Plan $p, array $in, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->writer)->post(route('strategy.act', $p->id), $in);
    }

    public function test_الطريقُ_كاملاً(): void
    {
        $this->actingAs($this->writer)->get(route('strategy.index'))->assertOk()->assertSee('ابدأ خطة');
        $this->post(route('strategy.store'), ['company' => $this->co->id, 'name' => 'خطة النمو', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])->assertRedirect();
        $p = Plan::sole();
        $this->get(route('strategy.index'))->assertRedirect(route('strategy.show', $p->id));
        $this->get(route('strategy.edit', $p->id))->assertOk()->assertSee('اكتب إلى أين نريد أن نصل.');
        $this->send($p, ['do' => 'submit'])->assertSessionHasErrors('plan');
        foreach ([['do' => 'frame', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'owner_id' => $this->writer->id, 'aim' => 'المورد الأول'], ['do' => 'points', 'kind' => 'pestle', 'place' => 'legal', 'text' => 'اشتراط ترخيص جديد'],
            ['do' => 'goals', 'objective_id' => $this->goal->id], ['do' => 'measures', 'metric' => 'sales.confirmed', 'span' => 'month', 'target' => '500', 'currency' => 'KWD'],
            ['do' => 'initiatives', 'name' => 'فتح فرع الجهراء', 'person_id' => $this->writer->id, 'due_on' => '2026-10-31']] as $in) $this->send($p, $in)->assertSessionHasNoErrors()->assertRedirect();
        $point = PlanDesk::latest($p)->points()->first()->key;
        $this->send($p, ['do' => 'evidence', 'key' => $point, 'role' => 'supports', 'kind' => 'public', 'url' => 'https://moh.example.test/r', 'seen_on' => '2026-06-30'])->assertSessionHasNoErrors();
        foreach ([['do' => 'measures', 'metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '-5', 'currency' => 'KWD'], ['do' => 'measures', 'metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '0', 'currency' => 'KWD'], ['do' => 'points', 'kind' => 'swot', 'place' => 'legal', 'text' => 'x'],
            ['do' => 'initiatives', 'name' => 'x', 'person_id' => 'لا أحد']] as $bad) $this->send($p, $bad)->assertSessionHasErrors();
        $this->get(route('strategy.edit', $p->id))->assertOk()->assertSee('moh.example.test')->assertSee('أرسلها للاعتماد');
        $this->send($p, ['do' => 'submit'])->assertSessionHasNoErrors();
        $this->get(route('strategy.show', $p->id))->assertOk()->assertSee('تنتظر الاعتماد')->assertDontSee('اعتمد الخطة');
        $this->send($p, ['do' => 'approve'])->assertForbidden();
        $this->actingAs($this->approver)->get(route('strategy.show', $p->id))->assertSee('اعتمد الخطة');
        $this->send($p, ['do' => 'return', 'note' => 'أضف هدفاً للجودة'], $this->approver)->assertSessionHasNoErrors();
        $this->actingAs($this->writer)->get(route('strategy.show', $p->id))->assertSee('أضف هدفاً للجودة');
        $this->send($p, ['do' => 'submit']);
        // بلا بصمة ما عُرض لا يُعتمد شيء، ومعها يُعتمد ما عُرض
        $this->send($p, ['do' => 'approve'], $this->approver)->assertSessionHasErrors('plan');
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', (string) $this->get(route('strategy.show', $p->id))->getContent(), $m));
        $this->send($p, ['do' => 'approve', 'seen' => $m[1]], $this->approver)->assertSessionHasNoErrors();

        // القراءةُ تبدأ بأين نحن، قبل التحليل والنماذج
        $this->actingAs($this->writer)->get(route('strategy.show', $p->id))->assertOk()->assertSeeInOrder(['أين نحن منها اليوم', 'تأخر 2 من 3', 'ما الذي تأخر', 'الوصول إلى مئة عميل', 'راجع الخطة', 'على ماذا بُنيت', 'بدليل', 'النسخ'])->assertDontSee('أسند دليلاً');
        $key = $this->initiativeKey($p);
        $this->send($p, ['do' => 'ask', 'key' => $key])->assertSessionHasNoErrors();
        $this->actingAs($this->approver)->get(route('strategy.show', $p->id))->assertSee('أنشئ المشروع');
        $this->send($p, ['do' => 'project_yes', 'key' => $key], $this->approver)->assertSessionHasNoErrors();

        $asks = \App\Support\Insights\Strategy\PlanReviewing::asks(\App\Support\Insights\Strategy\PlanPage::now($this->writer, $p)['lines']);
        $this->send($p, ['do' => 'review'])->assertSessionHasErrors();
        $this->send($p, ['do' => 'review', 'why' => array_map(fn () => 'تأخر الترخيص', $asks), 'note' => 'نركز على الجهراء', 'next_on' => '2026-08-01'])->assertSessionHasNoErrors();
        $r = PlanReview::sole();
        $this->get(route('strategy.review', [$p->id, $r->id]))->assertOk()->assertSee('لماذا: تأخر الترخيص')->assertSee('سجّل القرار');
        $this->send($p, ['do' => 'decision', 'review' => $r->id, 'title' => 'نؤخر الأحمدي', 'due' => '2026-09-01'])->assertRedirect(route('strategy.review', [$p->id, $r->id]));

        $this->send($p, ['do' => 'next'])->assertRedirect(route('strategy.edit', $p->id));
        $this->get(route('strategy.edit', $p->id))->assertOk()->assertSee('لماذا نغيّر الخطة؟');
        $this->send($p, ['do' => 'drop', 'part' => 'goals', 'key' => PlanDesk::latest($p)->goals()->first()->key])->assertSessionHasNoErrors();
        $this->get(route('strategy.difference', $p->id))->assertOk()->assertSee('صار أسهل')->assertSee('حُذف «الوصول إلى مئة عميل».');
        $this->send($p, ['do' => 'end', 'why' => 'دُمجت في خطة المجموعة'], $this->approver)->assertSessionHasNoErrors();
        $this->get(route('strategy.show', $p->id))->assertOk()->assertSee('دُمجت في خطة المجموعة')->assertDontSee('أكمل النسخة');
        $this->send($p, ['do' => 'submit'])->assertSessionHasErrors();
    }

    public function test_فعلٌ_مجهول_ومدخلٌ_معطوب(): void
    {
        $p = $this->drafted();
        $this->send($p, ['do' => 'x'])->assertStatus(422);
        $this->send($p, ['do' => ['a']])->assertStatus(422);
        $this->send($p, ['do' => 'points', 'kind' => ['swot'], 'place' => ['x'], 'text' => ['y']])->assertSessionHasErrors();
        $this->actingAs($this->writer)->get(route('strategy.difference', $p->id))->assertNotFound();
        $this->actingAs($this->writer)->get(route('strategy.index', ['company' => ['x']]))->assertRedirect();
    }

    public function test_تظهر_في_القائمة_لمن_فُعّلت_له(): void
    {
        $link = 'href="' . route('strategy.index') . '"';
        foreach (['okrs.board', 'system-map'] as $page) $this->actingAs($this->writer)->get(route($page))->assertOk()->assertSee($link, false);
        $this->on($this->co, false);
        foreach (['okrs.board', 'system-map'] as $page) $this->actingAs($this->writer)->get(route($page))->assertOk()->assertDontSee($link, false);
    }
}
