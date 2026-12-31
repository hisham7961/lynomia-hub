<?php

namespace App\Console\Commands;

use App\Support\Fabric\Keep\Clearing;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** يزيل ما انتهت مدّةُ حفظه من حقائق المصادر، شركةً شركة. بلا مدّةٍ مختارةٍ لا يزيل شيئاً، ولا يُجدوَل أصلاً. */
class HubFabricClear extends Command
{
    protected $signature = 'hub:fabric-clear {--company= : شركةٌ واحدةٌ برقمها} {--seconds=240 : كم يعمل، وما بقي في الليلة التالية}';

    protected $description = 'يزيل حقائق المصادر التي انتهت مدة حفظها كما اختارها المالك، ويكتب ما ذهب ولماذا';

    public function handle(Clearing $clearing): int
    {
        $t0 = microtime(true);
        [$facts, $records, $failed] = [0, 0, 0];
        $companies = $this->option('company') === null ? Clearing::due() : array_values(array_intersect(Clearing::due(), [(string) $this->option('company')]));
        foreach ($companies as $company) {
            // عطلُ شركةٍ لا يوقف غيرَها
            try {
                $went = $clearing->clear($company, $t0 + max(1, (int) $this->option('seconds')));
                $facts += array_sum(array_column($went, 'facts'));
                $records += array_sum(array_column($went, 'records'));
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'إزالة حقائق المصادر: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error("{$company} — تعذّرت الإزالة");
            }
        }
        $isCut = microtime(true) >= $t0 + max(1, (int) $this->option('seconds'));
        $this->line("ذهب من الحقائق {$facts}، ومن حالاتها {$records}." . ($isCut ? ' وانتهى الوقت قبل أن يكتمل.' : ''));
        Health::beat('fabric-clear', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : ($isCut ? 'partial' : 'ok'), $failed ? "تعذّر في {$failed} شركة" : ($isCut ? 'لم يكتمل في وقته' : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
