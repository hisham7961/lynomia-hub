<?php

namespace Tests\Feature\Review18;

use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

class GiveToQueriesTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    public function test_شاشةُ_المهمّة_على_الجوال_تزيد_استعلاماتُها_مع_كلِّ_موظفٍ_رقميٍّ_في_الشركة(): void
    {
        $t = Task::create(['title' => 'بلا مسؤول', 'status' => 'جديدة', 'company_id' => $this->alpha->id]);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->lead)['access_token']));
        $count = function (int $listed) use ($h, $t): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->assertCount($listed, $h->getJson('/api/mobile/v1/ops/workforce/tasks/' . $t->id)->assertOk()->json('data.give_to'));

            return $n;
        };
        $this->hired();
        $count(1);
        $one = $count(1);
        foreach (range(2, 6) as $i) $this->hired(['name' => 'رقمي ' . $i]);
        // خمسةٌ زادوا: استعلامٌ لكلٍّ منهم كثير، وهي نحوُ أربعةٍ وعشرين
        $this->assertLessThanOrEqual($one + 5, $count(6), "بواحدٍ {$one}");
    }
}
