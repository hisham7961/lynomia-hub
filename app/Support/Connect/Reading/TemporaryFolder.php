<?php

namespace App\Support\Connect\Reading;

use Closure;
use Generator;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;

/**
 * مجلّدٌ فارغٌ لعملٍ واحد، يذهب مع انتهائه. وما يقع فيه أثناءَ ذلك غيرُ مختوم، فلا يكون بين الملفّات المحفوظة أبداً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/TemporaryFolder.php
 */
final class TemporaryFolder
{
    private const NAMED = 'hub-work-';

    /** أطولُ ممّا يأخذه أيُّ عملٍ فيه. مجلّدٌ أقدمُ من هذا ماتت عمليّتُه. */
    private const LOST_AFTER_SECONDS = 3 * 3600;

    /**
     * @template TResult
     * @param  Closure(string): TResult  $work  يُعطى مسارَ المجلّد
     * @return TResult
     */
    public static function during(Closure $work): mixed
    {
        $folder = self::made();

        try {
            return $work($folder);
        } finally {
            (new Filesystem)->deleteDirectory($folder);
        }
    }

    /**
     * لعملٍ يسلّم ما يجده واحداً بعد واحد: يبقى المجلّدُ ما دام أحدٌ يأخذ منه.
     *
     * @template TKey
     * @template TValue
     * @param  Closure(string): Generator<TKey, TValue>  $work
     * @return Generator<TKey, TValue>
     */
    public static function whileItTells(Closure $work): Generator
    {
        $folder = self::made();

        try {
            yield from $work($folder);
        } finally {
            (new Filesystem)->deleteDirectory($folder);
        }
    }

    private static function made(): string
    {
        self::clearLost();
        $folder = sys_get_temp_dir().'/'.self::NAMED.bin2hex(random_bytes(12));

        return mkdir($folder, 0o700) ? $folder : throw new RuntimeException('لا مكانَ لملفّاتٍ مؤقّتة');
    }

    /** عمليّةٌ قُتلت لم تأخذ شيئاً معها. والتاليةُ تفعل. */
    private static function clearLost(): void
    {
        foreach (glob(sys_get_temp_dir().'/'.self::NAMED.'*', GLOB_ONLYDIR) ?: [] as $folder) {
            if ((int) @filemtime($folder) < time() - self::LOST_AFTER_SECONDS) {
                (new Filesystem)->deleteDirectory($folder);
            }
        }
    }
}
