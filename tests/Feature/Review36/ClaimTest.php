<?php

namespace Tests\Feature\Review36;

use App\Models\AiRun;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Workforce\DigitalCase;

/** عاملان قرآ قائمةَ الانتظار معاً، وأنهى الأوّلُ الجولةَ قبل أن يأخذها الثاني: شرطُ «في الصفّ» وحدَه يمنع تشغيلَها ثانيةً */
class ClaimTest extends DigitalCase
{
    public function test_a_round_finished_between_reading_the_queue_and_taking_it_is_not_taken_again(): void
    {
        $r = $this->run1($this->given($this->hired()));
        $done = false;
        DB::listen(function ($q) use (&$done, $r) {
            // قُرئت القائمة: يُنهيها العاملُ الآخرُ الآن
            if ($done || ! str_starts_with($q->sql, 'select') || ! str_contains($q->sql, 'ai_runs') || ! in_array('queued', $q->bindings, true)) return;
            $done = true;
            DB::table('ai_runs')->where('id', $r->id)->update(['state' => 'review', 'lease' => null]);
        });
        $got = Runner::claim();
        $this->assertTrue($done);
        $this->assertSame([null, 'review'], [$got, $r->fresh()->state], 'أُعيد تشغيلُ جولةٍ انتهت');
    }
}
