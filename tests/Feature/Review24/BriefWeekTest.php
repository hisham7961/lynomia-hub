<?php

namespace Tests\Feature\Review24;

use App\Support\Ai\Brief\ExecBrief;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BriefWeekTest extends TestCase
{
    public function test_من_حدّث_موجزَه_بيده_في_الأسبوع_لا_يصله_إشعارُ_الأحد_ولم_يُشعَر_قطّ(): void
    {
        $this->seedCore();
        Settings::put('ai.exec_brief', '1', 'test');
        $this->travelTo('2026-12-29 10:00:00');
        ExecBrief::run(force: true, only: $this->owner);
        $this->assertSame(0, DB::table('notifications_hub')->where('kind', ExecBrief::KIND)->count());
        $this->travelTo('2027-01-03 07:40:00');
        ExecBrief::run();
        $this->assertSame(1, DB::table('notifications_hub')->where('kind', ExecBrief::KIND)->where('user_id', $this->owner->id)->count());
    }
}
