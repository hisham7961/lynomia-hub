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

    /** كم ملفّاً يُسمّى مما بقي */
    private const NAMED = 20;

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
        $n = array_fill_keys([Resealing::PLAIN, Resealing::SEALED, Resealing::OLDER, Resealing::BROKEN, Resealing::UNREAD], 0);
        [$done, $stay, $kept, $broken, $unread] = [0, 0, [], [], []];
        foreach (Resealing::files() as $name => $path) {
            $is = Resealing::standing($path);
            if ($is === Resealing::BROKEN) $broken[] = $name;
            if ($is === Resealing::UNREAD) $unread[] = $name;
            if ($write ? $is === Resealing::PLAIN : $open && in_array($is, [Resealing::SEALED, Resealing::OLDER], true)) {
                if ($open && Resealing::mustStaySealed($path)) {
                    $stay++;
                } elseif ($write ? Resealing::seal($path) : Resealing::open($path)) {
                    $done++;
                    $is = $write ? Resealing::SEALED : Resealing::PLAIN;
                } else {
                    $kept[] = $name;
                }
            }
            $n[$is]++;
        }
        $public = Resealing::inPublicFolder();
        Sealing::remember(['plain' => $n[Resealing::PLAIN], 'broken' => $n[Resealing::BROKEN], 'unread' => $n[Resealing::UNREAD], 'public' => $public]);

        if ($done > 0) hub_audit($write ? Sealing::AUDIT_SEALED : Sealing::AUDIT_OPENED, null, null, Counted::of($done, 'file'), ['after' => ['done' => $done, 'left' => count($kept) + count($unread)]]);
        if ($write || $open) $this->line(($write ? 'خُتم الآن: ' : 'فُتح الآن: ') . $done . '.');
        $this->line('مختوم: ' . ($n[Resealing::SEALED] + $n[Resealing::OLDER]) . '. بلا ختم: ' . $n[Resealing::PLAIN] . '.');
        if ($n[Resealing::OLDER] > 0) $this->warn('بمفتاح سابق: ' . $n[Resealing::OLDER] . '. شغّل hub:rekey --write قبل نزعه.');
        if ($stay > 0) $this->warn('بقي مختوماً: ' . $stay . '. أول ما فيه يشبه علامة الختم، فلا يُحفظ إلا مختوماً.');
        if ($public > 0) $this->warn('مستندات قديمة في المجلد العام، بلا ختم: ' . $public . '. شغّل hub:privatize-files أولاً ثم أعد هذا.');
        if ($broken !== []) $this->told('لا يفتحها مفتاح على هذا الخادم، أو تغيّرت على القرص: ' . count($broken) . '. تبقى كما هي.', $broken);
        if ($unread !== [] && ! $write && ! $open) $this->told('لا يقرؤها مستخدم هذا الأمر: ' . count($unread) . '. شغّله بمستخدم خادم الويب.', $unread);
        if (($write || $open) && $kept = [...$unread, ...$kept]) $this->told('بقي كما هو: ' . count($kept) . '. تغيّر أثناء ذلك، أو لا مكان على القرص، أو يملكه مستخدم آخر: شغّل الأمر بمستخدم خادم الويب.', $kept);

        // وبلا كتابةٍ يُعدّ ما ينتظر الختمَ باقياً
        return count($broken) + count($unread) + count($kept) + (! $write && Sealing::on() ? $n[Resealing::PLAIN] : 0) > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param list<string> $files أسماؤها من جذر القرص، ليُعرف ما يُصلَح */
    private function told(string $what, array $files): void
    {
        $this->error($what);
        foreach (array_slice($files, 0, self::NAMED) as $name) $this->line('  ' . $name);
        if (count($files) > self::NAMED) $this->line('  وغيرها.');
    }

    private function busy(): int
    {
        $this->error('يعمل الآن في مكان آخر، أو تعمل إعادة التعمية.');

        return self::FAILURE;
    }
}
