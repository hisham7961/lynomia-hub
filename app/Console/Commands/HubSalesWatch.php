<?php

namespace App\Console\Commands;

use App\Support\Insights\Sales\SalesWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** رصدُ انخفاض المبيعات كلَّ صباح للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubSalesWatch extends Command
{
    protected $signature = 'hub:sales-watch {--company= : شركةٌ واحدة}';

    protected $description = 'يقارن مبيعات آخر ٢٨ يوماً بما قبلها، وينبّه مرّةً واحدةً ويقترح مهمّةَ متابعة';

    private const WORDS = ['off' => 'غيرُ مفعَّلةٍ أو بلا مصدرٍ مربوط، وأُغلق ما كان مفتوحاً', 'unknown' => 'الأرقامُ غيرُ متاحة، وبقي التنبيهُ على حاله', 'fine' => 'لا انخفاضَ يبلغ العتبة',
        'lasting' => 'ثبتت عند المستوى المنخفض، والتنبيهُ باقٍ',
        'raised' => 'تنبيهٌ جديد', 'updated' => 'التنبيهُ قائم', 'reopened' => 'عاد الانخفاضُ نفسُه', 'unavailable' => 'جداولُ التنبيه لم تُرحَّل بعد'];

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company'));
        $failed = $unknown = 0;
        foreach (SalesWatch::companies($only === '' ? null : $only) as $id) {
            try {
                $r = SalesWatch::check($id);
                if ($r['outcome'] === 'unknown') $unknown++;
                $this->line($id . ' — ' . self::WORDS[$r['outcome']] . ($r['pct'] === null ? '' : ' (' . $r['pct'] . '%)'));
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'رصد المبيعات: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error($id . ' — تعذّر الفحص');
            }
        }
        Health::beat('sales-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok',
            $failed ? "تعذّر فحصُ {$failed} شركة" : ($unknown ? "{$unknown} شركة أرقامُها غيرُ متاحة" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
