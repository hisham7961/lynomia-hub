<?php

namespace App\Console\Commands;

use App\Support\Documents\Sealing\Resealing;
use App\Support\Security\KeyRotation;
use Illuminate\Console\Command;

/**
 * الأصل: premier-dash bcbd06372، أمر premier:reencrypt
 *
 * آخرُ خطوةٍ في تبديل `APP_KEY`، وبعدها يُنزع السابقُ من الخادم. ويعمل كلَّ ليلةٍ ما دام مفتاحٌ سابقٌ مذكوراً
 * (routes/console.php). الخطواتُ كلُّها في `docs/RUNBOOKS.md` §١٨.
 */
class HubRekey extends Command
{
    protected $signature = 'hub:rekey {--write : يعيد التعمية بالمفتاح القائم}';

    protected $description = 'ما حُفظ معمّى بمفتاح تطبيق سابق. بلا خيار يعدّ ولا يغيّر';

    private const PLACES = ['settings' => 'الإعدادات السرية', 'record_versions' => 'أسرار في نسخ السجلات', 'files' => 'ملفات مختومة'];

    public function handle(KeyRotation $stored): int
    {
        $done = Resealing::alone(fn () => $this->rekey($stored, (bool) $this->option('write')));
        if ($done === null) $this->error('يعمل الآن في مكان آخر، أو يعمل ختم الملفات.');

        return $done ?? self::FAILURE;
    }

    private function rekey(KeyRotation $stored, bool $write): int
    {
        $found = $stored->run($write);
        [$older, $unreadable, $unwritten] = [KeyRotation::sum($found, KeyRotation::OLDER), KeyRotation::sum($found, KeyRotation::UNREADABLE), KeyRotation::sum($found, KeyRotation::UNWRITTEN)];

        $rows = array_filter($found, fn (array $n) => array_sum($n) > 0);
        $this->table(['المكان', 'بالمفتاح القائم', $write ? 'أعيدت تعميته' : 'بمفتاح سابق', 'لا يفتحه مفتاح', 'لم يُكتب'],
            array_map(fn (string $place, array $n) => [self::PLACES[$place] ?? $place, ...array_values($n)], array_keys($rows), $rows));

        if ($write && $older + $unwritten > 0) hub_audit(KeyRotation::AUDIT, null, null, null, ['after' => ['again' => $older, 'unreadable' => $unreadable, 'unwritten' => $unwritten]]);
        if ($unreadable + $unwritten > 0) {
            $this->error('بقي كما هو: ' . ($unreadable + $unwritten) . '. لا تنزع المفتاح السابق حتى تعرف السبب.');

            return self::FAILURE;
        }
        if (! $write && $older > 0) {
            $this->warn('ما زال بمفتاح سابق: ' . $older . '. شغّل هذا بـ--write قبل نزعه.');

            return self::FAILURE;
        }
        $this->info('كل ما حُفظ معمّى فهو بالمفتاح القائم.' . (KeyRotation::hasOlderKey() ? ' احذف السابق من APP_PREVIOUS_KEYS.' : ''));

        return self::SUCCESS;
    }
}
