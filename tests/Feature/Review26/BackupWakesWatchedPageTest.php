<?php

namespace Tests\Feature\Review26;

use App\Support\Insights\Strategy\Market\PageDesk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** «ما أُوقف بعد النسخة يبقى موقوفاً» (`BackupStopped`): وصفحةُ منافسٍ أُوقفت مراقبتُها ليست فيه */
class BackupWakesWatchedPageTest extends TestCase
{
    use PageFixture;

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
        $this->beforeApplicationDestroyed(fn () => $this->file !== '' && is_file($this->file) ? unlink($this->file) : null);
    }

    private function backup(): void
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $this->file = storage_path('app/backups/r26-' . Str::random(8) . '.json'));
    }

    public function test_صفحةٌ_أُوقفت_مراقبتُها_بعد_النسخة_تعود_الاستعادةُ_فتطلبها(): void
    {
        $p = $this->watch();
        $this->backup();
        $this->travelTo('2026-07-02 15:00');
        PageDesk::turn($this->rep, $p, 'off');

        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]));
        $this->asked = [];
        $this->travelTo('2026-07-04 10:00');
        $this->artisan('hub:page-watch');

        $this->assertSame(['off', []], [$p->refresh()->state, $this->asked]);
    }
}
