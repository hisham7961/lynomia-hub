<?php

namespace Tests\Feature\Partials;

use App\Models\Strategy\Improvement;
use App\Models\Task;
use Tests\Feature\Strategy\WorthFixture;
use Tests\TestCase;

/** ما تعلّمناه من تحسينٍ انتهى يظهر لمن يعلّق تحسيناً بعده (E-049) */
class LessonTest extends TestCase
{
    use WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    private function learns(Improvement $i, string $said, $u = null)
    {
        return $this->actingAs($u ?? $this->keeper)->from(route('value.show', $i->id))->post(route('value.act'), ['do' => 'learn', 'improvement' => $i->id, 'lesson' => $said]);
    }

    public function test_يُكتب_بعد_التصديق_ويُقرأ_عند_التحسين_التالي(): void
    {
        $i = $this->measured();
        $this->learns($i, 'قبل أوانه')->assertSessionHasErrors('lesson');
        $this->attests($i);
        $this->actingAs($this->keeper)->get(route('value.show', $i->id))->assertOk()->assertSee('ماذا تعلّمنا؟');
        $this->learns($i, '')->assertSessionHasErrors('lesson');
        $this->learns($i, 'نقيس شهرين لا شهراً')->assertSessionHasNoErrors();
        $this->get(route('value.show', $i->id))->assertOk()->assertSee('نقيس شهرين لا شهراً');
        Task::create(['title' => 'مهمة تالية', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $this->get(route('value.index', ['company' => $this->co->id]))->assertOk()->assertSee('ماذا تعلّمنا من قبل')->assertSee('نقيس شهرين لا شهراً');
        $this->assertSame((string) $this->keeper->id, $i->fresh()->lesson_by);
    }

    public function test_لا_يكتبه_ولا_يقرؤه_من_لا_يقرأ_المقياس_او_من_شركة_اخرى(): void
    {
        $i = $this->measured();
        $this->attests($i);
        $this->learns($i, 'زادت المبيعات 60 ديناراً')->assertSessionHasNoErrors();
        $blind = $this->reader([$this->co->id], array_diff_key(self::worthMatrix(), ['fin' => 1]));
        $this->actingAs($blind)->get(route('value.show', $i->id))->assertOk()->assertDontSee('زادت المبيعات');
        $this->get(route('value.index', ['company' => $this->co->id]))->assertOk()->assertDontSee('زادت المبيعات');
        $this->learns($i, 'غيره', $blind)->assertSessionHasErrors('lesson');
        $far = $this->reader([$this->company('شركة باء')->id], self::worthMatrix());
        $this->learns($i, 'غيره', $far)->assertNotFound();
        $this->learns($i, 'غيره', $this->reader([$this->co->id], array_map(fn () => ['v' => 1], self::worthMatrix())))->assertForbidden();
        $this->assertSame('زادت المبيعات 60 ديناراً', $i->fresh()->lesson);
    }
}
