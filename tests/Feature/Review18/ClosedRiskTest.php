<?php

namespace Tests\Feature\Review18;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Duties\DutiesFixture;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** `closed: null` لمن حُجبت عنه حالةُ الخطر، وبجانبها ما يقولها */
class ClosedRiskTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth, RefreshDatabase;

    public function test_من_حُجبت_عنه_حالةُ_الخطر_يعرف_أنه_أُغلق_من_سكوت_ما_ينقصه(): void
    {
        $this->bootDuties();
        $open = $this->risk(['review_on' => '2027-01-01']);
        $shut = $this->risk(['review_on' => '2027-01-01']);
        DB::table('issues')->where('id', $shut->id)->update(['status' => 'مغلقة']);
        $u = $this->person(['issues' => ['v' => 1]], [], ['field_rules' => ['issues' => ['status' => 'hide']]]);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
        $see = fn (string $id) => array_diff_key($h->getJson("/api/mobile/v1/ops/compliance/issues/{$id}")->assertOk()->json('data.risk'), ['id' => 1]);

        // سجلّان لا يختلفان إلا في الحالة المحجوبة
        $this->assertSame($see($open->id), $see($shut->id));
    }
}
