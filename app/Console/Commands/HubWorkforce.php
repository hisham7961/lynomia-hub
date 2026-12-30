<?php

namespace App\Console\Commands;

use App\Support\Ai\Workforce\Runner;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** عاملُ الموظفين الرقميين. وعطلٌ في منتصف خطوةٍ يترك صفَّها، فتُستأنف بعد انتهاء عقدها أو تنتظر إنساناً */
class HubWorkforce extends Command
{
    protected $signature = 'hub:workforce {--seconds=50 : أقصى ما يبدأ فيه خطوةً جديدة}';

    protected $description = 'يشغّل ما ينتظر من مهام الموظفين الرقميين، خطوةً خطوةً';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('ai_runs')) return self::SUCCESS;
        $t0 = microtime(true);
        try {
            $r = Runner::tick(max(1, min(300, (int) $this->option('seconds'))));
            $this->line("بدأ من نفسه: {$r['started']}، وعُمل على: {$r['worked']}");
        } catch (\Throwable $e) {
            report($e);
            ErrorLog::capture('php', 'الموظفون الرقميون: ' . class_basename($e), $e->getFile(), $e->getLine());
        }
        Health::beat('workforce', (int) round((microtime(true) - $t0) * 1000), isset($e) ? 'fail' : 'ok', isset($e) ? 'تعذّرت خطوة، وتُستأنف بعد انتهاء عقدها' : null);

        return isset($e) ? self::FAILURE : self::SUCCESS;
    }
}
