<?php

namespace App\Console\Commands;

use App\Support\Ops\Health;
use App\Support\Platform\Counted;
use App\Support\Security\Scanning\FileScans;
use Illuminate\Console\Command;

/** الأصل: premier-dash bcbd06372، أمر premier:scan-files */
class HubScanFiles extends Command
{
    protected $signature = 'hub:scan-files {--minutes=30 : أقصى مدّة، وصفرٌ بلا حدّ لأوّل مرّة}';

    protected $description = 'يفحص الملفات المحفوظة قبل وصل الفاحص، ويعيد فحص ما مضى على فحصه شهر';

    public function handle(): int
    {
        if (! FileScans::on()) {
            $this->line('لا فاحص ملفات موصول. يُكتب عنوانه في الإعدادات (files.scanner).');
            Health::beat('scan-files', 0, 'ok', 'لا فاحص موصول');

            return self::SUCCESS;
        }
        $t0 = microtime(true);
        $got = FileScans::sweep(max(0, (int) $this->option('minutes')) * 60);
        $this->line('فُحص ' . Counted::of($got['looked'], 'file') . '، وحُجب ' . Counted::of($got['blocked'], 'file') . ($got['silent'] ? '. توقف لأن الفاحص لا يجيب' : ($got['left'] ? '. بقي غيرها لليلة القادمة' : '')) . '.');
        Health::beat('scan-files', (int) round((microtime(true) - $t0) * 1000), $got['silent'] ? 'fail' : 'ok', $got['silent'] ? 'الفاحص لا يجيب' : null);

        return $got['silent'] ? self::FAILURE : self::SUCCESS;
    }
}
