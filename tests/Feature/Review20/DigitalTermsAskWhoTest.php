<?php

namespace Tests\Feature\Review20;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Support\Ai\Workforce\Staff;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعةٌ مستقلّة للدفعة ٢٠ — متى تُسأل عن هويّتك في شروط الموظف الرقميّ (العقد، «الوصول: المعاني» ١). كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح. */
class DigitalTermsAskWhoTest extends DigitalCase
{
    private function waiting(): AiDeploymentVersion
    {
        $this->assertTrue(Staff::create($this->boss, $this->terms())['ok'], 'التمهيد');

        return AiDeployment::query()->sole()->versions()->sole();
    }

    public function test_من_كتب_الشروط_يسال_من_هو_قبل_ان_يقال_له_لا_تعتمد_ما_كتبت(): void
    {
        $v = $this->waiting();
        $res = $this->actingAs($this->boss)->post(route('ai.workforce.decide', [$v->deployment_id, $v->id]), ['decision' => 'approve', 'seal' => $v->seal()]);
        $this->assertStringNotContainsString('stepup', (string) $res->headers->get('Location'), 'كاتبُ الشروط لا يعتمدها، فيُسأل عن هويّته ثم يُردّ. والعقدُ يقول: من لا حقَّ له يُردّ قبل أن يُسأل');
    }

    public function test_رفض_الشروط_يسال_من_انت_والرفض_لا_يسال(): void
    {
        $v = $this->waiting();
        $this->actingAs($this->lead)->post(route('ai.workforce.decide', [$v->deployment_id, $v->id]), ['decision' => 'reject', 'why' => 'السقف كبير']);
        $this->assertSame('rejected', $v->fresh()->state, 'رفض صاحبُ القرار الشروطَ فسُئل عن هويّته وبقيت تنتظر، والعقدُ يقول: الرفضُ لا يسأل');
    }
}
