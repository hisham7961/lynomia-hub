<?php

namespace App\Support\Documents\Sealing;

use App\Models\ReportExport;
use App\Support\Documents\OnDisk;
use Closure;
use Generator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Platform/UnsealedFiles.php، والتبديلُ من KeptFile::sealAgain
 *
 * **ما حُفظ قبل الختم يُختم، وما خُتم بمفتاحٍ سابقٍ يُختم بالقائم، وما خُتم يُفتح إن رُجع عن الختم.**
 *
 * كلُّ ملفٍّ يُكتب بجانبه، ثم يُقرأ للتأكّد، ثم يحلّ محلَّه. فما على القرص ملفٌّ كاملٌ في كلِّ لحظة، ومن انقطع يُعاد
 * تشغيلُه. ويبقى صاحبُه وإذنُه: من شغّل الأمرَ بمستخدمٍ آخر لا يُغلق الملفَّ في وجه خادم الويب. ويتغيّر تاريخُه:
 * النسخُ التزايديُّ يعرف به أنّ الملفَّ تغيّر، وإلا بقيت نسختُه بمفتاحٍ حُذف.
 */
final class Resealing
{
    public const PLAIN = 'plain';

    public const SEALED = 'sealed';

    /** بمفتاحٍ سابقٍ ما زال مذكوراً */
    public const OLDER = 'older';

    /** لا يفتحه مفتاحٌ على هذا الخادم، أو تغيّر */
    public const BROKEN = 'broken';

    /** لا يقرؤه مستخدمُ الأمر، فلا يُعرف أمختومٌ هو وبأيِّ مفتاح */
    public const UNREAD = 'unread';

    /** آخرُ اسم ما يُكتب بجانب الملفّ قبل أن يحلّ محلَّه */
    public const BESIDE = '.sealing';

    /**
     * أمرٌ واحدٌ يبدّل الملفات في الوقت الواحد. والقفلُ على ملفٍّ لا في الخبيئة: من قُتل يُترك قفلُه معه، فلا ينتظره من بعده.
     *
     * @return int|null لا شيءَ إن كان غيرُه يعمل
     */
    public static function alone(Closure $work): ?int
    {
        $path = storage_path('framework/resealing.lock');
        if (! is_dir(dirname($path))) @mkdir(dirname($path), 0775, true);
        $lock = @fopen($path, 'c') ?: @fopen($path, 'r');   // وقد أنشأه مستخدمٌ آخر
        if ($lock === false) throw new RuntimeException('تعذّر فتحُ القفل storage/framework/resealing.lock');

        try {
            return flock($lock, LOCK_EX | LOCK_NB) ? $work() : null;
        } finally {
            fclose($lock);
        }
    }

    /** اسمٌ لكلِّ كتابة: اثنان يكتبان ملفّاً واحداً لا يختلط ما يكتبان */
    public static function beside(string $path): string
    {
        return $path . '.' . bin2hex(random_bytes(4)) . self::BESIDE;
    }

    /** @return Generator<string, string> المستنداتُ على القرص وملفّاتُ التقارير: مسارُها من جذره ⇒ مكانُها الحقيقيّ */
    public static function files(): Generator
    {
        foreach ([...Sealing::FOLDERS, Sealing::REPORTS] as $folder) {
            foreach (self::under($folder) as $name => $path) {
                if (Str::endsWith($name, self::BESIDE)) {
                    if (filemtime($path) < time() - 86400) @unlink($path);   // تركه أمرٌ قُطع
                } elseif (Sealing::mayHold($name . '/') && ! self::growing($name)) {   // و«hub» نفسُه إن لم يُقرأ
                    yield $name => $path;
                }
            }
        }
    }

    /** مستنداتٌ في المجلّد العامّ لم تُنقل إلى الخاصّ. لا تُختم هناك: قد يقدّمها خادمُ الويب بلا مرورٍ بنا */
    public static function inPublicFolder(): int
    {
        $n = 0;
        foreach (self::under(Sealing::PUBLIC_FOLDER) as $name => $path) $n += (int) (Sealing::inPublicFolder($name) && is_file($path));

        return $n;
    }

    public static function standing(string $path): string
    {
        $head = is_dir($path) ? null : SealedFile::head($path);
        if ($head === null) return self::UNREAD;
        if (! SealedFile::resembles($head)) return self::PLAIN;

        try {
            $sealed = new SealedFile($path);
            $sealed->ends();

            return $sealed->underOlderKey() ? self::OLDER : self::SEALED;
        } catch (SealBroken) {
            return self::BROKEN;
        }
    }

    /** يُكتب من جديدٍ بالمفتاح القائم، مقروءاً كان أو مختوماً @return bool false = بقي كما هو */
    public static function seal(string $path): bool
    {
        return self::swap($path, true);
    }

    public static function open(string $path): bool
    {
        return self::swap($path, false);
    }

    /** أأوّلُ ما في داخله كأوّل المختوم؟ لو كُتب مقروءاً لظُنّ مختوماً تلف */
    public static function mustStaySealed(string $path): bool
    {
        try {
            return SealedFile::resembles((new SealedFile($path))->part(0));
        } catch (SealBroken) {
            return false;
        }
    }

    /** ما لا يُفتح، أو لا يُكتب، أو لا مكانَ له، يبقى كما هو ولا يوقف ما بعده */
    private static function swap(string $path, bool $sealed): bool
    {
        clearstatcache(true, $path);
        $was = @stat($path);
        $beside = self::beside($path);
        $to = $was === false ? false : @fopen($beside, 'xb');
        if ($to === false) return false;

        try {
            chmod($beside, 0600);   // حتى يأخذ إذنَ ما يحلّ محلَّه
            $digest = hash_file('sha256', SealedStream::of($path));
            $content = fopen(SealedStream::of($path), 'rb');
            if ($digest === false || $content === false) return false;
            if ($sealed) {
                SealedFile::seal(KeptFile::pieces($content), $to);
            } else {
                foreach (KeptFile::pieces($content) as $piece) if (fwrite($to, $piece) !== strlen($piece)) return false;
            }
            fclose($content);
            $kept = fflush($to) && fsync($to) && hash_file('sha256', SealedStream::of($beside)) === $digest;

            clearstatcache(true, $path);
            $is = @stat($path);
            // من بدّله أو حذفه أثناء ذلك أحقُّ به
            $kept = $kept && $is !== false && [$is['ino'], $is['size'], $is['mtime']] === [$was['ino'], $was['size'], $was['mtime']];

            return $kept && self::handOver($beside, $was) && rename($beside, $path);
        } catch (Throwable) {
            return false;
        } finally {
            @fclose($to);
            @unlink($beside);
        }
    }

    /** @param array<array-key, int> $was */
    private static function handOver(string $new, array $was): bool
    {
        clearstatcache(true, $new);
        if (fileowner($new) !== $was['uid']) @chown($new, $was['uid']);
        if (filegroup($new) !== $was['gid']) @chgrp($new, $was['gid']);
        clearstatcache(true, $new);

        return fileowner($new) === $was['uid'] && filegroup($new) === $was['gid'] && chmod($new, $was['mode'] & 0777);
    }

    /** @return Generator<string, string> */
    private static function under(string $folder): Generator
    {
        $root = Storage::disk('local')->path('');
        foreach (OnDisk::under($root . $folder) as $asked => $path) yield substr($asked, strlen($root)) => $path;
    }

    /** ملفُّ تقريرٍ يُكتب صفحةً صفحة: ختمُه قبل أن يكتمل يقطعه */
    private static function growing(string $name): bool
    {
        return Str::startsWith($name, Sealing::REPORTS)
            && ReportExport::query()->whereKey(basename($name, '.csv'))->where('status', ReportExport::PREPARING)->exists();
    }
}
