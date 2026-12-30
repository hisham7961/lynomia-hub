<?php

namespace Tests\Feature\Review18;

use Tests\Feature\Duties\DutiesFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** «هذا الأسبوع» كما يقرؤه تطبيقُ 1.4.0 من هذا الخادم */
class WeekFromOldAppTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    public function test_تطبيقُ_1_4_0_يقول_لا_شيء_متأخر_لمن_حُجب_عنه_الموعدُ_وفي_شركته_التزامٌ_متأخر(): void
    {
        $this->bootDuties();
        $this->duty(['title' => 'رسومُ الرخصة', 'due' => '2027-03-05']);
        $u = $this->person(['compliance' => ['v' => 1]], [], ['field_rules' => ['compliance' => ['due' => 'hide']]]);
        $week = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/compliance?company=' . $this->co->id)->assertOk()->json('data.week');

        // compliance_screens.dart:208-223 يعزل `many`، وإن لم يبقَ غيرُه كتب `dutyWeekClear`: «لا شيء متأخر ولا مستحق خلال أسبوع.»
        $now = array_filter($week, fn (array $w) => $w['kind'] !== 'many');
        $this->assertNotSame([], $now, 'يقول «لا شيء متأخر»، وتحتها: ' . json_encode(array_map(fn (array $w) => $w['title'] . ' · ' . $w['why'], $week), JSON_UNESCAPED_UNICODE));
    }
}
