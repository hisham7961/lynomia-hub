<?php

namespace App\Console\Commands;

use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** رصدُ ما تغيّر في الأرقام، مجموعةً مجموعة، للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubChangesWatch extends Command
{
    protected $signature = 'hub:changes-watch {--company= : شركةٌ واحدة}';

    protected $description = 'ينبّه مرّةً واحدةً لكلِّ ملاحظة: هامشٌ نزل، ومصروفٌ غيرُ معتاد، ودفعةٌ كبيرة، واعتمادٌ على عميلٍ أو صنفٍ أو مورّد، وسعرُ شراءٍ ارتفع';

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company'));
        $failed = $unknown = 0;
        foreach (ChangeCatalogue::GROUPS as $group => $g) {
            $watch = new ChangeWatch($group);
            foreach ($watch->companies($only === '' ? null : $only) as $id) {
                try {
                    $r = $watch->check($id);
                    if ($r['outcome'] === 'unknown') $unknown++;
                    $this->line("{$g['label']} {$id} — " . match ($r['outcome']) {
                        'off' => "غيرُ مفعَّلة، وأُغلق {$r['closed']}",
                        'unknown' => 'الأرقامُ غيرُ مكتملة، وبقي ما كان على حاله',
                        'unavailable' => 'جداولُ التنبيه لم تُرحَّل بعد',
                        default => "مفتوح {$r['open']}، جديد {$r['raised']}، أُغلق {$r['closed']}",
                    });
                } catch (\Throwable $e) {
                    $failed++;
                    report($e);
                    ErrorLog::capture('php', "رصد ما تغيّر ({$g['label']}): " . class_basename($e), $e->getFile(), $e->getLine());
                    $this->error("{$g['label']} {$id} — تعذّر الفحص");
                }
            }
        }
        Health::beat('changes-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok',
            $failed ? "تعذّر {$failed} فحص" : ($unknown ? "{$unknown} فحص أرقامُه غيرُ مكتملة" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
