<?php

namespace Tests\Feature\Review26;

use App\Models\KeyResult;
use App\Models\Objective;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use Tests\Feature\Strategy\WorthFixture;
use Tests\TestCase;

/** `improvements.unit` أربعون خانة و`key_results.unit` ثمانون: تُقصّ عند الكتابة وتُقابَل كاملةً عند القياس */
class SmallLimitsTest extends TestCase
{
    use WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    public function test_تحسينٌ_وحدةُ_مقياسه_أطولُ_من_أربعين_خانةً_لا_يُقاس_أبداً(): void
    {
        $goal = Objective::create(['title' => 'خدمةٌ أسرع', 'company_id' => $this->co->id]);
        $kr = KeyResult::create(['objective_id' => $goal->id, 'company_id' => $this->co->id, 'title' => 'تذاكرُ مفتوحة', 'source' => 'count', 'src_module' => 'tickets', 'src_status' => 'جديدة', 'start_value' => 10, 'target_value' => 2, 'unit' => 'تذكرةٌ مفتوحةٌ من عملاء باقة المتاجر في الكويت والسعودية']);
        $this->tickets(3);
        $i = $this->improve(['gauge' => 'result:' . $kr->id, 'days' => 7, 'expected' => null, 'note' => null]);
        $this->does('2026-07-10');
        $this->travelTo('2026-07-18 09:00');

        $this->assertNull(WorthWatch::blocked($i->refresh(), Stage::of($i)));
    }
}
