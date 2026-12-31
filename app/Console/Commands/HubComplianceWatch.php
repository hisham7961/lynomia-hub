<?php

namespace App\Console\Commands;

use App\Support\Insights\Duties\DutyWatch;
use App\Support\Insights\Duties\PlanWatch;
use App\Support\Law\LawWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** رصدُ الالتزامات والمخاطر وخطط الاستمرارية ومواعيد الملف القانوني للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubComplianceWatch extends Command
{
    protected $signature = 'hub:compliance-watch {--company= : شركةٌ واحدة}';

    protected $description = 'ينبّه مرّةً واحدةً لكلِّ التزامٍ أو خطرٍ أو خطّةٍ أو موعدٍ قانونيٍّ يحتاج عملاً، ويقترح مهمّةَ متابعةٍ واحدة';

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company')) ?: null;
        $failed = 0;
        foreach ([['الالتزامات', new DutyWatch()], ['الاستمرارية', new PlanWatch()], ...array_map(fn (LawWatch $w) => ['الملف القانوني', $w], LawWatch::each())] as [$what, $watch]) {
            foreach ($watch->companies($only) as $id) {
                try {
                    $r = $watch->check($id);
                    $this->line("{$what} {$id} — " . match ($r['outcome']) {
                        'off' => "غيرُ مفعَّلة، وأُغلق {$r['closed']}",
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
        Health::beat('compliance-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok', $failed ? "تعذّر {$failed} فحص" : null);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
