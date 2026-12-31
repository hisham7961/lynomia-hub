<?php

namespace Tests\Feature\Review19;

use App\Models\Approval;
use App\Models\User;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** صفحةُ الويب تقول للمعتمِد «المبلغ محجوب عن دورك: اسأل من يراه قبل أن تحسم»، وبطاقةُ الجوال تُسقطه صامتةً ومعها زرُّ الاعتماد */
class MobileApprovalHidesSilentlyTest extends TestCase
{
    use InteractsWithMobileAuth;
    use MasksReader;

    private function card(User $u, Approval $a): array
    {
        $h = $this->bearer($this->mobileLogin($u, (string) $u->id)['access_token']);

        return array_diff_key($this->getJson("/api/mobile/v1/approvals/{$a->id}", $h)->assertOk()->json('data.approval'), ['id' => 1, 'created_at' => 1]);
    }

    public function test_المعتمد_من_الجوال_لا_يعلم_أن_في_الطلب_مبلغا_محجوبا_عنه(): void
    {
        $this->seedCore();
        $new = fn (?float $v) => Approval::create(['title' => 'طلب صرف', 'type' => 'مالية', 'status' => 'معلّق', 'amount' => $v, 'requested_by' => $this->owner->id]);
        $masked = $this->card($this->reader(['approvals' => ['amount']], ['approve']), $new(55555.5));
        $this->assertTrue($masked['can_decide'], 'له أن يعتمد');
        $this->assertStringNotContainsString('55555', json_encode($masked));
        $open = $this->card($this->reader([], ['approve']), $new(null));
        $this->assertNotEquals($open, $masked, 'بطاقةُ طلبٍ بمبلغٍ محجوبٍ هي حرفاً بطاقةُ طلبٍ بلا مبلغ: يعتمد وهو لا يعلم');
    }
}
