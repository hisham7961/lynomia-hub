<?php

namespace Tests\Feature\Review26;

use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use Tests\Feature\Strategy\WorthFixture;
use Tests\TestCase;

/** القيمةُ لا يصدّقها من عمل: لا بحسابه، ولا بحسابٍ ثانٍ له */
class WorthBySecondPersonTest extends TestCase
{
    use WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    public function test_من_وضع_كلمةَ_مرور_من_نفّذ_التحسين_يصدّق_قيمتَه(): void
    {
        $i = $this->measured();
        $this->keeper->forceFill(['password_set_by' => $this->judge->id])->saveQuietly();

        $this->assertSame('403', $this->whyNot(fn () => $this->attests($i)));
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
    }

    public function test_من_أنشأ_المهمةَ_وطلبها_يصدّق_قيمتَها(): void
    {
        $this->actingAs($this->judge)->post(route('m.store', 'tasks'), ['title' => 'مهمةٌ كتبها من يصدّق', 'companyId' => $this->co->id, 'status' => 'جديدة', 'assigneeId' => $this->keeper->id])->assertSessionHasNoErrors();
        $this->task = Task::query()->where('title', 'مهمةٌ كتبها من يصدّق')->sole();
        $this->assertDatabaseHas('audits', ['module' => 'tasks', 'record_id' => $this->task->id, 'user_id' => $this->judge->id]);
        $i = $this->measured();

        $this->assertSame('403', $this->whyNot(fn () => $this->attests($i)));
    }
}
