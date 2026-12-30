<?php

namespace Tests\Feature\Review20;

use App\Models\Policy;
use App\Support\Insights\Duties\Written;
use App\Support\Platform\TwoPeople;
use Tests\Feature\Duties\DutiesFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ٢٠ — من يعتمد نسخةَ الإجراء. كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح */
class SecondPersonOnWrittenVersionsTest extends TestCase
{
    use DutiesFixture;

    public function test_من_وضع_كلمة_مرور_كاتب_الاجراء_يعتمد_نسخته(): void
    {
        $this->bootDuties();
        $m = ['policies' => ['v' => 1, 'a' => 1, 'e' => 1, 'approve' => 1]];
        [$writer, $second] = [$this->person($m), $this->person($m)];
        $p = Policy::create(['title' => 'إقفال الشهر', 'cat' => Written::PROCEDURE, 'status' => 'مسودة', 'company_id' => $this->co->id]);
        $to = route('compliance.written', $p->id);
        $this->actingAs($writer)->post($to, ['do' => 'write', 'body' => 'الخطوة الأولى'])->assertSessionHasNoErrors();
        $this->post($to, ['do' => 'send'])->assertSessionHasNoErrors();
        $writer->forceFill(['password_set_by' => $second->id])->saveQuietly();
        $this->assertSame('you_set_their_password', TwoPeople::oneOf($second->refresh(), [(string) $writer->id]));

        $this->actingAs($second)->post($to, ['do' => 'approve', 'seen' => Written::versions($p)->first()->seen()]);
        $this->assertSame('waiting', Written::versions($p)->first()->state, 'اعتمد النسخةَ من يدخل باسم كاتبها');
    }
}
