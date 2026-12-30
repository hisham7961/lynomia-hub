<?php

namespace App\Console\Commands;

use App\Support\Insights\Books\BooksWatch;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** رصدُ الدفاتر المستوردة كلَّ صباح للشركات المفعَّل لها. وعطلُ شركةٍ لا يوقف البقيّة. */
class HubBooksWatch extends Command
{
    protected $signature = 'hub:books-watch {--company= : شركةٌ واحدة}';

    protected $description = 'يفحص الدفاتر المستوردة: ذممٌ متأخّرة، وقيدٌ غيرُ متوازن، وبنودٌ معلَّقة، ونقدٌ سالب — وتنبيهٌ واحدٌ لكلِّ حالة';

    private const RULES = ['overdue' => 'الذمم المتأخّرة', 'unbalanced' => 'توازن القيود', 'suspense' => 'البنود المعلَّقة', 'cash_negative' => 'النقد الدفتريّ'];

    private const WORDS = ['off' => 'غيرُ مفعَّل، وأُغلق ما كان مفتوحاً', 'unknown' => 'غيرُ معلوم، وبقي التنبيهُ على حاله', 'fine' => 'سليم', 'raised' => 'تنبيهٌ جديد', 'updated' => 'التنبيهُ قائم',
        'reopened' => 'عادت الحالةُ نفسُها', 'unavailable' => 'جداولُ التنبيه لم تُرحَّل بعد'];

    public function handle(): int
    {
        $t0 = microtime(true);
        $only = trim((string) $this->option('company'));
        $failed = $unknown = 0;
        foreach (BooksWatch::companies($only === '' ? null : $only) as $id) {
            try {
                $r = BooksWatch::check($id);
                if (in_array('unknown', $r, true)) $unknown++;
                $this->line($id . ' — ' . implode('، ', array_map(fn ($k, $o) => self::RULES[$k] . ': ' . self::WORDS[$o], array_keys($r), $r)));
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                ErrorLog::capture('php', 'رصد الدفاتر: ' . class_basename($e), $e->getFile(), $e->getLine());
                $this->error($id . ' — تعذّر الفحص');
            }
        }
        Health::beat('books-watch', (int) round((microtime(true) - $t0) * 1000), $failed ? 'fail' : 'ok',
            $failed ? "تعذّر فحصُ {$failed} شركة" : ($unknown ? "{$unknown} شركة في دفترها ما لا يُعلم بعد" : null));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
