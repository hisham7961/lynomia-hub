<?php

namespace Tests\Feature\Review18;

use Tests\Feature\Duties\DutiesFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * «هذا الأسبوع» لمن حُجب عنه الموعد. تطبيقُ 1.4.0 يعزل البنودَ الجامعة (`many`) ثم يكتب «لا شيء متأخر» إن لم يبقَ غيرُها.
 * القرار: لا يتغيّر الخادم، ويُصلَح في 1.5.0 (`lib/features/ops/compliance_screens.dart` واختبارُه). وهنا ما يعتمد عليه ذلك الإصلاح:
 * البندُ الجامع يقول بمفتاحٍ ثابتٍ (`state: withheld`، و`unsure`) إنّ الموعدَ محجوب، وبجملته إنّ فيها ما قد تأخّر، ولا يعرض عملاً لا يملكه القارئ.
 */
class WeekFromOldAppTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    public function test_الخادمُ_يقول_إنّ_الموعدَ_محجوبٌ_وقد_يكون_فيها_ما_تأخّر(): void
    {
        $this->bootDuties();
        $this->duty(['title' => 'رسومُ الرخصة', 'due' => '2027-03-05']);
        $u = $this->person(['compliance' => ['v' => 1]], [], ['field_rules' => ['compliance' => ['due' => 'hide']]]);
        $week = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/ops/compliance?company=' . $this->co->id)->assertOk()->json('data.week');

        $this->assertSame([['many', 'withheld', 'موعدُها محجوبٌ عنك: التزام واحد', 'قد يكون فيها ما تأخّر', false, true]],
            array_map(fn (array $w) => [$w['kind'], $w['state'], $w['title'], $w['why'], $w['do'], $w['unsure']], $week));
    }
}
