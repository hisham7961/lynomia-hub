<?php

namespace App\Console\Commands;

use App\Support\Documents\Sealing\Resealing;
use App\Support\Documents\Sealing\Sealing;
use App\Support\Platform\Counted;
use Illuminate\Console\Command;

/** الأصل: premier-dash bcbd06372، أمر premier:seal-files. ويعمل كلَّ ليلة ما دام الختمُ مشغّلاً (routes/console.php) */
class HubSealFiles extends Command
{
    protected $signature = 'hub:seal-files {--write : يختم ما لم يُختم} {--open : يفتح ما خُتم، لمن أطفأ الختم}';

    protected $description = 'ختم المستندات المحفوظة قبل تشغيل الختم. بلا خيار يعدّ ولا يغيّر';

    public function handle(): int
    {
        [$write, $open] = [(bool) $this->option('write'), (bool) $this->option('open')];
        if ($open ? Sealing::on() || $write : $write && ! Sealing::on()) {
            // وإلا حُفظ ما يُرفع بعد هذه اللحظة بعكس ما طُلب
            $this->error($open ? 'الختم يعمل. أطفئه من الإعدادات (files.sealed) أولاً، ثم شغّل هذا بـ--open وحده.' : 'الختم مطفأ. شغّله من الإعدادات (files.sealed) أولاً.');

            return self::FAILURE;
        }

        return Resealing::alone(fn () => $this->walk($write, $open)) ?? $this->busy();
    }

    private function walk(bool $write, bool $open): int
    {
        $n = [Resealing::PLAIN => 0, Resealing::SEALED => 0, Resealing::OLDER => 0, Resealing::BROKEN => 0];
        [$done, $kept] = [0, 0];
        foreach (Resealing::files() as $path) {
            $is = Resealing::standing($path);
            if ($write ? $is === Resealing::PLAIN : $open && in_array($is, [Resealing::SEALED, Resealing::OLDER], true)) {
                if ($write ? Resealing::seal($path) : Resealing::open($path)) {
                    $done++;
                    $is = $write ? Resealing::SEALED : Resealing::PLAIN;
                } else {
                    $kept++;
                }
            }
            $n[$is]++;
        }
        Sealing::remember($n[Resealing::PLAIN], $n[Resealing::BROKEN]);

        if ($done > 0) hub_audit($write ? Sealing::AUDIT_SEALED : Sealing::AUDIT_OPENED, null, null, Counted::of($done, 'file'), ['after' => ['done' => $done, 'left' => $kept]]);
        if ($write || $open) $this->line(($write ? 'خُتم الآن: ' : 'فُتح الآن: ') . $done . '.');
        $this->line('مختوم: ' . ($n[Resealing::SEALED] + $n[Resealing::OLDER]) . '. بلا ختم: ' . $n[Resealing::PLAIN] . '.');
        if ($n[Resealing::OLDER] > 0) $this->warn('بمفتاح سابق: ' . $n[Resealing::OLDER] . '. شغّل hub:rekey --write قبل نزعه.');
        if ($n[Resealing::BROKEN] > 0) $this->error('لا يفتحها مفتاح على هذا الخادم، أو تغيّرت على القرص: ' . $n[Resealing::BROKEN] . '. تبقى كما هي.');
        if ($kept > 0) $this->error('بقي كما هو: ' . $kept . '. تغيّر أثناء ذلك، أو لا مكان على القرص، أو يملكه مستخدم آخر: شغّل الأمر بمستخدم خادم الويب.');

        // وبلا كتابةٍ يُعدّ ما ينتظر الختمَ باقياً
        return $kept + $n[Resealing::BROKEN] + (! $write && Sealing::on() ? $n[Resealing::PLAIN] : 0) > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function busy(): int
    {
        $this->error('يعمل الآن في مكان آخر، أو تعمل إعادة التعمية.');

        return self::FAILURE;
    }
}
