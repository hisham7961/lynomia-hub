<?php

namespace Tests\Feature\Review24;

use App\Models\Asset;
use App\Models\AssetCustody;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Brief\ExecBrief;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Sensitivity;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\AskHub\AskReadyCase;

class CeilingAndScopeTest extends AskReadyCase
{
    public function test_طلبُ_إجازةٍ_لا_يُفتح_اسمُه_يخرج_سرّيّاً_لا_مقيَّداً(): void
    {
        $e = Employee::create(['name' => 'موظف ألف', 'company_id' => $this->alpha->id]);
        LeaveRequest::create(['emp_id' => $e->id, 'type' => 'مرضية', 'date_from' => now()->addDays(3)->toDateString(), 'days' => 2, 'status' => 'مقدّم', 'company_id' => $this->alpha->id]);
        $this->asker->role->forceFill(['matrix' => ['leaves' => ['v' => 0, 'e' => 1]] + $this->asker->role->matrix])->save();
        $r = AskTools::run('hub_waiting', [], $this->asker->fresh());
        $this->assertNotSame([], $r['rows']);
        $this->assertSame(C::RESTRICTED, Sensitivity::result(['tool' => 'hub_waiting'] + $r));
    }

    /** الموجزُ يُحفظ أسبوعاً ويقرؤه المالكُ بأيِّ شركةٍ اختار، وأقسامُ الربح والبيانات فيه لكلِّ الشركات */
    public function test_موجزٌ_بناه_المالكُ_وشركةٌ_مختارةٌ_ينقصه_تنبيهُ_غيرِها_ولا_يقول(): void
    {
        $a = Asset::create(['name' => 'حاسوبُ باء QWXZ', 'company_id' => $this->beta->id, 'status' => 'قيد الاستخدام']);
        AssetCustody::create(['asset_id' => $a->id, 'permit_no' => 'P-1', 'at' => now()->subDays(20), 'action' => 'تسليم', 'status' => 'ساري', 'due' => now()->subDays(9)->toDateString()]);
        $build = function () {
            Cache::flush();
            ExecBrief::run(force: true, only: $this->owner);

            return json_encode(ExecBrief::shown($this->owner), JSON_UNESCAPED_UNICODE);
        };
        $this->actingAs($this->owner);
        $this->assertStringContainsString('QWXZ', $build());
        session(['hub.company' => (string) $this->alpha->id]);
        $said = $build();
        $this->assertTrue(str_contains($said, 'QWXZ') || str_contains($said, 'شركةُ ألِف'), $said);
    }
}
