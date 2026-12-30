<?php

namespace App\Support\Documents\Sealing;

use Closure;
use Generator;
use RuntimeException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/KeptFile.php
 *
 * **ملفٌّ محفوظٌ يُفتح من مساره، مختوماً كان أو مقروءاً.** المسارُ الخامُّ (`Storage::path()` و`storage_path()`)
 * قد يقع على ملفٍّ مختوم، فمن يقرأ محتواه أو طولَه أو نوعَه يأخذ مسارَه من هنا. والوجودُ والحذفُ على المسار الخامّ.
 */
final class KeptFile
{
    /** حيث يُقرأ. ويُفتح أوّلُه الآن: بعد أن تخرج الترويسةُ لا يُقال إنه لا يُفتح @throws SealBroken */
    public static function at(string $path): string
    {
        if (! SealedFile::is($path)) return $path;
        (new SealedFile($path))->part(0);

        return SealedStream::of($path);
    }

    /** طولُ محتواه لا طولُه على القرص. ويُعرف ولو لم يُفتح */
    public static function size(string $path): int
    {
        return (int) @filesize(SealedFile::is($path) ? SealedStream::of($path) : $path);
    }

    /** نوعُه من محتواه، وفراغٌ حين لا يُعرف: قائمةٌ لا تسقط بملفٍّ واحدٍ لا يُفتح */
    public static function mime(string $path): string
    {
        try {
            return (string) @mime_content_type(self::at($path));
        } catch (SealBroken) {
            return '';
        }
    }

    /**
     * لبرنامجٍ لا يقرأ إلا ملفّاً على القرص (`pdftotext`، وفاتحُ ZIP، ومستورِدُ PDF): المقروءُ بمساره، والمختومُ نسخةٌ
     * مفكوكةٌ لا يفتحها غيرُ مستخدم الخادم، تُمحى بانتهائه.
     *
     * @template T
     * @param Closure(string): T $use
     * @return T
     *
     * @throws SealBroken
     */
    public static function plainly(string $path, Closure $use): mixed
    {
        $copy = self::copy($path);

        try {
            return $use($copy === null ? $path : stream_get_meta_data($copy)['uri']);
        } finally {
            if ($copy !== null) fclose($copy);
        }
    }

    /** @return resource|null نسخةٌ مفكوكةٌ تبقى ما بقي مقبضُها، ولا شيءَ إن كان مقروءاً أصلاً @throws SealBroken */
    public static function copy(string $path)
    {
        if (! SealedFile::is($path)) return null;
        $copy = self::temporary();
        foreach ((new SealedFile($path))->content() as $part) {
            if (fwrite($copy, $part) !== strlen($part)) throw new RuntimeException('لم تُكتب نسخةُ الملفّ كاملة');
        }
        fflush($copy);

        return $copy;
    }

    /** @return resource لمستخدم الخادم وحدَه، ويُمحى بإغلاقه */
    public static function temporary()
    {
        $file = tmpfile();
        if ($file === false) throw new RuntimeException('لا مكانَ لملفٍّ مؤقّتٍ على الخادم');

        return $file;
    }

    /**
     * @param resource $file من حيث هو الآن إلى آخره
     * @return Generator<int, string>
     */
    public static function pieces($file): Generator
    {
        while (! feof($file)) {
            $piece = fread($file, 1 << 16);
            if ($piece === false) throw new RuntimeException('انقطعت قراءةُ الملفّ قبل آخره');
            if ($piece !== '') yield $piece;
        }
    }
}
