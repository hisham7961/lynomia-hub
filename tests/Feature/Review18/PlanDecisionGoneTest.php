<?php

namespace Tests\Feature\Review18;

use App\Models\Decision;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Strategy\StrategyFixture;
use Tests\TestCase;

class PlanDecisionGoneTest extends TestCase
{
    use InteractsWithMobileAuth, StrategyFixture;

    public function test_قرارُ_مراجعةٍ_حُذف_يُقال_للمالك_إنه_محجوبٌ_عنه(): void
    {
        $this->bootStrategy();
        $p = $this->approved();
        $one = PlanReviewing::take($this->writer, $p, array_map(fn () => 'تأخّر المورّد', PlanReviewing::asks(PlanPage::now($this->writer, $p)['lines'])), 'ملاحظة', '2026-10-01');
        PlanReviewing::decide($this->writer, $p, (string) $one->id, 'قرارُ المراجعة', 'لأن', null, null);
        Decision::query()->findOrFail($one->fresh()->decision_id)->delete();

        $see = $this->withHeaders($this->bearer($this->mobileLogin($this->owner)['access_token']))->getJson("/api/mobile/v1/ops/plans/{$p->id}/reviews/{$one->id}")->assertOk()->json('data');
        $this->assertSame([null, false], [$see['decision'], $see['decision_hidden']], 'المالكُ لا يُحجب عنه قرار: حُذف');
    }
}
