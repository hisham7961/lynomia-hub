<?php

namespace App\Console\Commands;

use App\Support\Insights\Strategy\PlanWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** موعدُ مراجعة الخطط وما تأخر فيها، كلَّ صباح. وعطلُ خطةٍ لا يوقف البقيّة. */
class HubPlanWatch extends Command
{
    protected $signature = 'hub:plan-watch';

    protected $description = 'ينبّه صاحبَ الخطة حين يحين موعدُ مراجعتها أو يتأخر فيها جديد';

    private const WORDS = ['off' => 'لا صاحبَ يقرؤها أو انتهت أو أُطفئت القدرة', 'fine' => 'لا شيء', 'raised' => 'تنبيهٌ جديد', 'updated' => 'التنبيهُ قائم', 'reopened' => 'عاد السببُ نفسُه', 'unavailable' => 'جداولُ التنبيه لم تُرحَّل بعد'];

    public function handle(): int
    {
        if (! SchemaCache::hasTable('strategic_plans')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد، ولا يُقال «تعثّر»
        $t0 = microtime(true);
        $failed = 0;
        foreach (PlanWatch::plans() as $p) {
            try {
                $this->line($p->id . ' — ' . self::WORDS[PlanWatch::check($p)]);
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'متابعة الخطط: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error($p->id . ' — تعذّر الفحص');
            }
        }
        Health::beat('plan-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok', $failed ? "تعذّر فحصُ {$failed} خطة" : null);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
