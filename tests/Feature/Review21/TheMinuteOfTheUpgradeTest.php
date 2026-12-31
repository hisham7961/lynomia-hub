<?php

namespace Tests\Feature\Review21;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/** `.cpanel.yml` يسحب الكودَ ثم ينسخ ثم يهاجر: بين السحب والهجرة دقائقُ يعمل فيها الجدولُ بلا الجداول الجديدة */
final class TheMinuteOfTheUpgradeTest extends TestCase
{
    use FabricWorld;

    /** شرطٌ يرمي يقطع `schedule:run` في تلك الدقيقة: ما بعده في القائمة لا يعمل */
    public function test_دقيقة_الجدول_تنقطع_بين_سحب_الإصدار_وهجرته_ولم_تفعل_شركة_شيئا(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('تغييرُ الجداول يُودع معاملةَ الاختبار على MySQL');
        $this->seedCore();
        foreach (array_reverse(glob(database_path('migrations/2027_01_05_0002*.php')) ?: []) as $file) (require $file)->down();

        $broken = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            try {
                $event->filtersPass($this->app);
            } catch (\Throwable) {
                $broken[] = $event->expression . ' ' . strstr((string) $event->command, 'hub:');
            }
        }
        $this->assertSame([], $broken);
    }
}
