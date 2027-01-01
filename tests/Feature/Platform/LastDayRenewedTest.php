<?php

namespace Tests\Feature\Platform;

use App\Models\HubNotification;
use App\Support\Platform\Approvals\ApprovalLife;
use App\Support\Platform\ApprovalService;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

class LastDayRenewedTest extends TestCase
{
    use MakesApprovals;

    public function test_a_reopened_request_with_a_new_deadline_is_reminded_again(): void
    {
        $this->seedCore();
        $boss = $this->approver('boss@test.local');
        $this->hubSetting('approval.expire_days', '3');
        $this->hubSetting('approval.reopen_on_change', '1');
        $ap = $this->workRequest($this->employee, $boss);
        $first = $ap->expires_at->copy();
        $this->travelTo($first->copy()->setTime(9, 0));
        $this->assertSame(1, ApprovalLife::lastDay());
        $this->actingAs($boss);
        $this->assertTrue(ApprovalService::decide((string) $ap->id, 'approve', $boss, [])->decided());
        $this->actingAs($this->employee);
        $ap->fresh()->forceFill(['amount' => 3000])->save();
        $a = $ap->fresh();
        $this->assertTrue($a->isPending());
        $this->assertTrue($a->expires_at->greaterThan($first), 'مهلةٌ جديدة');
        $this->travelTo($a->expires_at->copy()->setTime(9, 0));
        $this->assertSame(1, ApprovalLife::lastDay(), 'لا تذكيرَ بالمهلة الثانية');
        $this->assertSame(2, HubNotification::where('kind', ApprovalLife::LAST_DAY)->where('user_id', $boss->id)->count());
    }
}
