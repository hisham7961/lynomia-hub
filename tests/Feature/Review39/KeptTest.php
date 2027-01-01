<?php

namespace Tests\Feature\Review39;

use App\Models\Strategy\PageFact;
use App\Models\Strategy\PageVersion;
use App\Support\Research\Limits\DayLimits;
use App\Support\Research\Rules\ReadingStop;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** النسخةُ تعيد ما استُخرج، ولا ترفع إيقافاً وُضع بعدها */
class KeptTest extends TestCase
{
    use PageFixture;

    public function test_backup_and_return(): void
    {
        $this->bootPages();
        $this->actingAs($this->owner);
        $this->watch(['facts' => '1']);
        DB::table(DayLimits::OF_COMPANIES)->insert(['company_id' => $this->co->id, 'a_day' => 9]);
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        try {
            $had = [PageFact::count(), PageVersion::count(), (string) PageVersion::query()->orderBy('id')->value('text')];
            PageFact::query()->delete();
            PageVersion::query()->delete();
            ReadingStop::stop($this->owner, 'بعد النسخة');
            $this->assertSame(0, Artisan::call('hub:import', ['file' => $files[0]]), Artisan::output());
            $this->assertSame($had, [PageFact::count(), PageVersion::count(), (string) PageVersion::query()->orderBy('id')->value('text')]);
            $this->assertTrue(ReadingStop::on());
            $this->assertSame(9, DayLimits::company((string) $this->co->id));
        } finally {
            unlink($files[0]);
        }
    }
}
