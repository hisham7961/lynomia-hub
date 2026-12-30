<?php

namespace App\Support\Documents\Sealing;

use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Platform/UnsealedFiles.php، والتبديلُ من KeptFile::sealAgain
 *
 * **ما حُفظ قبل الختم يُختم، وما خُتم بمفتاحٍ سابقٍ يُختم بالقائم، وما خُتم يُفتح إن رُجع عن الختم.**
 *
 * كلُّ ملفٍّ يُكتب بجانبه، ثم يُقرأ للتأكّد، ثم يحلّ محلَّه. فما على القرص ملفٌّ كاملٌ في كلِّ لحظة، ومن انقطع يُعاد
 * تشغيلُه. ويبقى صاحبُه وإذنُه وتاريخُه: من شغّل الأمرَ بمستخدمٍ آخر لا يُغلق الملفَّ في وجه خادم الويب.
 */
final class Resealing
{
    public const PLAIN = 'plain';

    public const SEALED = 'sealed';

    /** بمفتاحٍ سابقٍ ما زال مذكوراً */
    public const OLDER = 'older';

    /** لا يفتحه مفتاحٌ على هذا الخادم */
    public const BROKEN = 'broken';

    /** آخرُ اسم ما يُكتب بجانب الملفّ قبل أن يحلّ محلَّه */
    public const BESIDE = '.sealing';

    /** أمرٌ واحدٌ يبدّل الملفات في الوقت الواحد @return int|null لا شيءَ إن كان غيرُه يعمل */
    public static function alone(Closure $work): ?int
    {
        $lock = Cache::lock('hub:resealing', 6 * 3600);
        if (! $lock->get()) return null;

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** اسمٌ لكلِّ كتابة: اثنان يكتبان ملفّاً واحداً لا يختلط ما يكتبان */
    public static function beside(string $path): string
    {
        return $path . '.' . bin2hex(random_bytes(4)) . self::BESIDE;
    }

    /** @return Generator<int, string> المستنداتُ على القرص بمساراتها الكاملة. ومجلّدٌ آخر يُطلب باسمه */
    public static function files(string ...$and): Generator
    {
        $root = Storage::disk('local')->path('');
        foreach ([...Sealing::FOLDERS, ...$and] as $folder) {
            foreach (self::under($root . $folder) as $path) {
                if (in_array($folder, $and, true) || Sealing::covers(substr($path, strlen($root)))) yield $path;
            }
        }
    }

    public static function standing(string $path): string
    {
        try {
            return ! SealedFile::is($path) ? self::PLAIN : ((new SealedFile($path))->underOlderKey() ? self::OLDER : self::SEALED);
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

    private static function swap(string $path, bool $sealed): bool
    {
        clearstatcache(true, $path);
        $was = @stat($path);
        $beside = self::beside($path);
        $to = $was === false ? false : @fopen($beside, 'xb');
        if ($to === false) return false;
        chmod($beside, 0600);   // حتى يأخذ إذنَ ما يحلّ محلَّه

        try {
            $digest = hash_file('sha256', KeptFile::at($path));
            $content = fopen(KeptFile::at($path), 'rb');
            if ($content === false) return false;
            if ($sealed) {
                SealedFile::seal(KeptFile::pieces($content), $to);
            } else {
                stream_copy_to_stream($content, $to);
            }
            fclose($content);
            $kept = fflush($to) && fsync($to) && hash_file('sha256', KeptFile::at($beside)) === $digest;

            clearstatcache(true, $path);
            $is = @stat($path);
            // من بدّله أو حذفه أثناء ذلك أحقُّ به
            $kept = $kept && $is !== false && [$is['ino'], $is['size'], $is['mtime']] === [$was['ino'], $was['size'], $was['mtime']];

            return $kept && self::handOver($beside, $was) && rename($beside, $path);
        } catch (SealBroken) {
            return false;
        } finally {
            fclose($to);
            if (is_file($beside)) @unlink($beside);
        }
    }

    /** @param array<array-key, int> $was */
    private static function handOver(string $new, array $was): bool
    {
        clearstatcache(true, $new);
        if (fileowner($new) !== $was['uid']) @chown($new, $was['uid']);
        if (filegroup($new) !== $was['gid']) @chgrp($new, $was['gid']);
        clearstatcache(true, $new);

        return fileowner($new) === $was['uid'] && filegroup($new) === $was['gid'] && chmod($new, $was['mode'] & 0777) && touch($new, $was['mtime']);
    }

    /** أسماءُ المجلّد كلُّها أوّلاً: يُبدَّل ما فيه ونحن نمرّ عليه @return Generator<int, string> */
    private static function under(string $folder): Generator
    {
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            $path = rtrim($folder, '/') . '/' . $name;
            if ($name === '.' || $name === '..' || is_link($path)) continue;
            if (is_dir($path)) {
                yield from self::under($path);
            } elseif (! Str::endsWith($name, self::BESIDE)) {
                yield $path;
            } elseif (filemtime($path) < time() - 86400) {
                @unlink($path);   // تركه أمرٌ قُطع
            }
        }
    }
}
