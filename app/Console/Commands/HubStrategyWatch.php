<?php

namespace App\Console\Commands;

use App\Support\Insights\Strategy\Entry\EntryWatch;
use App\Support\Insights\Strategy\Flow\FlowWatch;
use App\Support\Insights\Strategy\Market\MarketWatch;
use App\Support\Insights\Strategy\Market\RivalAnswers;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Console\Command;

/** ما قدُم أو حان في أقسام الاستراتيجية، كلَّ صباح. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubStrategyWatch extends Command
{
    protected $signature = 'hub:strategy-watch';

    protected $description = 'ينبّه حين تقدُم أسعارُ المنافسين أو ما قامت عليه ورقةُ دخول سوق، ويقيس التحسينات بعد أيامها، وما جاوز مهلةَ مرحلته، ويُغلق ما انتهى خبرُه';

    private const WORDS = ['off' => 'القدرةُ مطفأة', 'fine' => 'لا شيء', 'raised' => 'تنبيهٌ جديد', 'updated' => 'التنبيهُ قائم', 'reopened' => 'عاد السببُ نفسُه', 'unavailable' => 'جداولُ التنبيه لم تُرحَّل بعد'];

    private int $failed = 0;

    public function handle(): int
    {
        if (! SchemaCache::hasTable('process_limits')) return self::SUCCESS;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا عملَ بعد
        $t0 = microtime(true);
        $this->each('السوق', [''], function () {
            MarketWatch::sweep();

            return 'fine';
        });
        $this->each('أسعار المنافسين', CompanyFeatures::onlyEnabled(SectionAccess::MARKET), MarketWatch::old(...));
        $this->each('الردود على المنافسين', RivalAnswers::due(), RivalAnswers::check(...));
        $this->each('أوراق الدخول', EntryWatch::markets(), EntryWatch::check(...));
        $this->each('التحسينات', WorthWatch::improvements(), WorthWatch::check(...));
        $this->each('مهل المراحل', FlowWatch::places(), FlowWatch::check(...));
        Health::beat('strategy-watch', (int) round((microtime(true) - $t0) * 1000), $this->failed ? 'fail' : 'ok', $this->failed ? "تعذّر {$this->failed} من الفحوص" : null);

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param list<string> $ids @param callable(string): string $do */
    private function each(string $what, array $ids, callable $do): void
    {
        foreach ($ids as $id) {
            try {
                $this->line("{$what} {$id}: " . (self::WORDS[$do($id)] ?? ''));
            } catch (\Throwable $e) {
                $this->failed++;
                report($e);
                ErrorLog::capture('php', "متابعة الاستراتيجية ({$what}): " . class_basename($e), $e->getFile(), $e->getLine());
                $this->error("{$what} {$id}: تعذّر الفحص");
            }
        }
    }
}
