<?php

namespace App\Console\Commands;

use App\Support\Documents\Sealing\Resealing;
use App\Support\Ops\Health;
use App\Support\Security\KeyRotation;
use Illuminate\Console\Command;

/**
 * الأصل: premier-dash bcbd06372، أمر premier:reencrypt
 *
 * آخرُ خطوةٍ في تبديل `APP_KEY`، وبعدها يُنزع السابقُ من الخادم. ويعمل كلَّ ليلة (routes/console.php): بلا مفتاحٍ سابقٍ
 * لا يكتب شيئاً، ويعدّ ما لا يفتحه القائم، فمن نزع السابقَ قبل أوانه أو استعاد نسخةً قديمةً يُقال له. الخطواتُ كلُّها في
 * `docs/RUNBOOKS.md` §١٨.
 */
class HubRekey extends Command
{
    protected $signature = 'hub:rekey {--write : يعيد التعمية بالمفتاح القائم}';

    protected $description = 'ما حُفظ معمّى بمفتاح تطبيق سابق. بلا خيار يعدّ ولا يغيّر';

    private const PLACES = ['settings' => 'الإعدادات السرية', 'approvals' => 'أسرار تنتظر الموافقة', 'record_versions' => 'أسرار في نسخ السجلات', 'files' => 'ملفات مختومة'];

    public function handle(KeyRotation $stored): int
    {
        $done = Resealing::alone(fn () => $this->rekey($stored, (bool) $this->option('write')));
        if ($done === null) $this->error('يعمل الآن في مكان آخر، أو يعمل ختم الملفات.');

        return $done ?? self::FAILURE;
    }

    private function rekey(KeyRotation $stored, bool $write): int
    {
        $t0 = microtime(true);
        $found = $stored->run($write);
        $n = array_map(fn (string $what) => KeyRotation::sum($found, $what), ['older' => KeyRotation::OLDER, 'unreadable' => KeyRotation::UNREADABLE, 'unwritten' => KeyRotation::UNWRITTEN, 'unread' => KeyRotation::UNREAD]);
        $kept = $n['unreadable'] + $n['unwritten'] + $n['unread'];
        // بلا مفتاحٍ سابقٍ مذكورٍ لم يفشل شيء: ما لا يُفتح يقوله مركزُ الأمان حتى يُصلَح، لا إنذارٌ كلَّ ليلة
        if ($write) Health::beat('rekey', (int) round((microtime(true) - $t0) * 1000), $kept > 0 && KeyRotation::hasOlderKey() ? 'fail' : 'ok', $kept > 0 ? 'لا يفتحه المفتاح القائم: ' . $kept : null);

        $rows = array_filter($found, fn (array $n) => array_sum($n) > 0);
        $this->table(['المكان', 'بالمفتاح القائم', $write ? 'أعيدت تعميته' : 'بمفتاح سابق', 'لا يفتحه مفتاح', 'لم يُكتب', 'لا يقرؤه مستخدم الأمر'],
            array_map(fn (string $place, array $n) => [self::PLACES[$place] ?? $place, ...array_values($n)], array_keys($rows), $rows));

        if ($write && $n['older'] + $n['unwritten'] > 0) hub_audit(KeyRotation::AUDIT, null, null, null, ['after' => ['again' => $n['older'], 'unreadable' => $n['unreadable'], 'unwritten' => $n['unwritten'] + $n['unread']]]);
        if ($kept > 0) {
            $this->error('بقي كما هو: ' . $kept . '. لا تنزع المفتاح السابق حتى تعرف السبب.');
            if ($n['unread'] > 0) $this->error('منها ما لا يقرؤه مستخدم هذا الأمر: شغّله بمستخدم خادم الويب.');
            foreach ($stored->kept() as $where) $this->line('  ' . $where);
            if ($kept > count($stored->kept())) $this->line('  وغيرها.');

            return self::FAILURE;
        }
        if (! $write && $n['older'] > 0) {
            $this->warn('ما زال بمفتاح سابق: ' . $n['older'] . '. شغّل هذا بـ--write قبل نزعه.');

            return self::FAILURE;
        }
        $this->info('كل ما حُفظ معمّى فهو بالمفتاح القائم.' . (KeyRotation::hasOlderKey() ? ' احذف السابق من APP_PREVIOUS_KEYS.' : ''));

        return self::SUCCESS;
    }
}
