<?php

namespace App\Console\Commands;

use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** تدقيقُ الدفاتر المستوردة كلَّ صباح للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubBooksAudit extends Command
{
    protected $signature = 'hub:books-audit {--company= : شركةٌ واحدة} {--seconds=300 : حدُّ الزمن لكلِّ شركة}';

    protected $description = 'يفحص الدفاتر المستوردة سنةً سنة: قيودٌ وفواتيرُ ودفعاتٌ لا يوافق بعضُها بعضاً. ولا يصحّح شيئاً';

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company'));
        $seconds = max(1, min(3000, (int) $this->option('seconds')));
        $failed = $left = 0;
        foreach (BooksAudit::companies($only === '' ? null : $only) as $id) {
            try {
                $r = BooksAudit::run($id, $seconds);
                $left += $r['left'];
                $this->line($id . ' — ' . ['off' => 'غيرُ مفعَّل، وأُغلق ما كان مفتوحاً', 'busy' => 'يُفحص الآن في تشغيلٍ آخر', 'done' => "سُئل {$r['asked']}" . ($r['left'] ? "، وبقي {$r['left']} للتشغيل التالي" : '')][$r['state']]);
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'تدقيق الدفاتر: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error($id . ' — تعذّر الفحص');
            }
        }
        Health::beat('books-audit', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok', $failed ? "تعذّر فحصُ {$failed} شركة" : ($left ? "بقي {$left} للتشغيل التالي" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
