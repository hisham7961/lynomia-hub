<?php

namespace Tests\Feature\Review21;

use Illuminate\Support\Facades\File;

/** نسخٌ احتياطيّةٌ في مجلّدٍ لهذا الاختبار وحدَه: مجلّدُ `storage` الحقيقيّ تقرؤه شاشةُ التشغيل واختباراتٌ أخرى */
trait BacksUpInItsOwnRoom
{
    private ?string $room = null;

    private function backup(): string
    {
        if ($this->room === null) {
            $this->room = sys_get_temp_dir() . '/review21-' . getmypid() . '-' . bin2hex(random_bytes(4));
            foreach (['app/backups', 'framework/cache', 'logs'] as $one) File::ensureDirectoryExists("{$this->room}/{$one}");
            $this->app->useStoragePath($this->room);
            $this->beforeApplicationDestroyed(fn () => File::deleteDirectory((string) $this->room));
        }
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob("{$this->room}/app/backups/hub-*.json") ?: [];
        sort($files);

        return (string) end($files);
    }
}
