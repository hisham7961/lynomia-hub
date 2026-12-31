<?php

namespace App\Console\Commands;

use App\Models\ReportExport;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use App\Support\Reports\ReportExporter;
use App\Support\Reports\Schedule\ReportDispatch;
use Illuminate\Console\Command;

/** كلَّ دقيقة: يُكمل ملفّاتِ التقارير التي طالت، ثم يرسل ما حان من المجدول، ثم يحذف ما انتهى وقتُه */
class HubReports extends Command
{
    protected $signature = 'hub:reports';

    protected $description = 'يرسل التقاريرَ المجدولة التي حان دورُها مرّةً لكلِّ مستلم، ويُكمل تجهيزَ ملفّاتها';

    public function handle(): int
    {
        if (! SchemaCache::hasTable('report_exports')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد، ولا يُقال «تعثّر»
        $t0 = microtime(true);
        $broken = 0;
        foreach (ReportExport::query()->where('status', ReportExport::PREPARING)->orderBy('created_at')->orderBy('id')->limit(20)->get() as $e) {
            /** @var ReportExport $e */
            if (microtime(true) - $t0 > 20) break;
            try {
                ReportExporter::advance($e, 15);
            } catch (\Throwable $x) {
                report($x);
                $broken++;
            }
        }
        $n = ReportDispatch::run();
        ReportDispatch::prune();
        $old = ReportExporter::purge();
        $this->line("أُرسل {$n['sent']}، لم يكتمل مصدرُه {$n['incomplete']}، بلا حقّ {$n['withheld']}، توقّف {$n['stopped']}، تعذّر {$n['failed']}، ملفّاتٌ حُذفت {$old}");
        $bad = $broken + $n['failed'];
        Health::beat('reports', (int) round((microtime(true) - $t0) * 1000), $bad ? 'fail' : 'ok', $bad ? "تعذّر {$bad}" : null);

        return $bad ? self::FAILURE : self::SUCCESS;
    }
}
