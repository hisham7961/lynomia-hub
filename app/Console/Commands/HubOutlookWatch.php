<?php

namespace App\Console\Commands;

use App\Support\Insights\Planning\BudgetWatch;
use App\Support\Insights\Planning\CashWatch;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Planning\SaidThen;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Console\Command;

/** رصدُ النقد القادم وموازنةِ المصروف كلَّ صباح للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubOutlookWatch extends Command
{
    protected $signature = 'hub:outlook-watch {--company= : شركةٌ واحدة}';

    protected $description = 'ينبّه مرّةً واحدةً حين يُتوقع أن ينزل النقدُ عن حدِّه أو يتجاوز المصروفُ موازنتَه، ويقترح مهمّةَ متابعة';

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company'));
        $failed = $unknown = 0;
        foreach (['النقد' => new CashWatch(), 'الموازنة' => new BudgetWatch()] as $what => $watch) {
            foreach ($watch->companies($only === '' ? null : $only) as $id) {
                try {
                    $r = $watch->check($id);
                    if ($r['outcome'] === 'unknown') $unknown++;
                    $this->line("{$what} {$id} — " . match ($r['outcome']) {
                        'off' => "غيرُ مفعَّلةٍ أو بلا دفترٍ مربوط، وأُغلق {$r['closed']}",
                        'unknown' => 'لا يُحكم عليه اليوم، وبقي ما كان على حاله',
                        'unavailable' => 'جداولُ التنبيه لم تُرحَّل بعد',
                        default => "مفتوح {$r['open']}، جديد {$r['raised']}، أُغلق {$r['closed']}",
                    });
                } catch (\Throwable $e) {
                    $failed++;
                    report($e);
                    ErrorLog::capture('php', "رصد {$what}: " . class_basename($e), $e->getFile(), $e->getLine());
                    $this->error("{$what} {$id} — تعذّر الفحص");
                }
            }
        }
        foreach (CompanyFeatures::onlyEnabled(Outlook::FORECAST, $only === '' ? null : [$only]) as $id) {
            try {
                $r = SaidThen::work($id);
                $this->line("ما قيل {$id} — حُفظ {$r['kept']}، وقيس {$r['checked']}، ولم يُعرف {$r['unknown']}");
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'حفظُ التوقع: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error("ما قيل {$id} — تعذّر حفظُه");
            }
        }
        Health::beat('outlook-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok',
            $failed ? "تعذّر {$failed} فحص" : ($unknown ? "{$unknown} فحص لم يُحكم عليه" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
