<?php

namespace App\Console\Commands;

use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Takes;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/**
 * كلَّ دقيقة: يحمل ما لم يتّسع له طلبُ صاحبه من ملفّات المصادر. الأوّلُ له الوقتُ كلُّه، وما بقي منه لمن يلي، وما لم يتمّ
 * يُستأنف في الدقيقة القادمة من حيث بلغ. ثم يمحو ما انتهى وقتُه منها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Jobs/Enterprise/CarryAFile.php وbackend/app/Console/Commands/ClearConnectFiles.php
 */
class HubConnectFiles extends Command
{
    /** ما بقي وهو أقلُّ من هذا لا يكفي ليُفتح فيه ملفٌّ آخر */
    private const LEAST_SECONDS = 5;

    protected $signature = 'hub:connect-files {--seconds=40 : كم يُحمل على الأكثر قبل أن يُترك ما بقي للدقيقة القادمة}';

    protected $description = 'يُكمل فحصَ ملفّات المصادر وإدخالَها واسترجاعَها، ويمحو ما انتهى وقتُه منها';

    public function handle(Takes $takes, Imports $imports): int
    {
        if (! SchemaCache::hasTable('connect_imports')) return self::SUCCESS;
        [$t0, $carried] = [microtime(true), []];
        $ends = $t0 + max(1, min(50, (int) $this->option('seconds')));

        try {
            while (($left = $ends - microtime(true)) >= self::LEAST_SECONDS || $carried === []) {
                if (($next = $takes->next($carried)) === null) break;
                $takes->carryOn($next, $left, isLast: $carried === []);
                $carried[] = $next;
            }
            $gone = $imports->sweep();
            $this->line('حُمل ' . count($carried) . "، ومُحي {$gone}");
            $isWell = true;
        } catch (\Throwable $e) {
            report($e);
            ErrorLog::capture('php', 'ملفّات المصادر: ' . class_basename($e), $e->getFile(), $e->getLine());
            $isWell = false;
        }

        Health::beat('connect-files', (int) round((microtime(true) - $t0) * 1000), $isWell ? 'ok' : 'fail', $isWell ? null : 'تعذّر العمل، ويُعاد في الدقيقة القادمة');

        return $isWell ? self::SUCCESS : self::FAILURE;
    }
}
