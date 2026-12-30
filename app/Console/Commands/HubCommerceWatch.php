<?php

namespace App\Console\Commands;

use App\Support\Insights\Commerce\CustomerWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** رصدُ الأصناف التي تنفد والعملاء المهمّين الذين توقّفوا، للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubCommerceWatch extends Command
{
    protected $signature = 'hub:commerce-watch {--company= : شركةٌ واحدة}';

    protected $description = 'ينبّه مرّةً واحدةً لكلِّ صنفٍ ينفد قبل توريده ولكلِّ عميلٍ مهمٍّ توقّف، ويقترح مهمّةَ متابعة';

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company'));
        $failed = $unknown = 0;
        foreach (['المخزون' => new StockWatch(), 'العملاء' => new CustomerWatch()] as $what => $watch) {
            foreach ($watch->companies($only === '' ? null : $only) as $id) {
                try {
                    $r = $watch->check($id);
                    if ($r['outcome'] === 'unknown') $unknown++;
                    $this->line("{$what} {$id} — " . match ($r['outcome']) {
                        'off' => "غيرُ مفعَّلةٍ أو بلا مصدرٍ مربوط، وأُغلق {$r['closed']}",
                        'unknown' => 'الأرقامُ غيرُ مكتملةٍ حتى أمس، وبقي ما كان على حاله',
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
        Health::beat('commerce-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok',
            $failed ? "تعذّر {$failed} فحص" : ($unknown ? "{$unknown} فحص أرقامُه غيرُ مكتملة" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
