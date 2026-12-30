<?php

namespace App\Support\Documents\Sealing;

use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/KeptFile.php
 *
 * **ملفٌّ محفوظٌ يُفتح من مساره، مختوماً كان أو مقروءاً.** المسارُ الخامُّ (`Storage::path()` و`storage_path()`)
 * قد يقع على ملفٍّ مختوم، فمن يقرأ محتواه أو طولَه أو نوعَه يأخذ مسارَه من هنا. والوجودُ والحذفُ على المسار الخامّ.
 *
 * وما دام الختمُ يعمل يُقرأ المقروءُ أيضاً من هنا لا بمساره: قد يُختم بين أخذ المسار وقراءته.
 */
final class KeptFile
{
    /** كم دقيقةً يُكتفى بأنّ ختمَه قُرئ كلُّه، ما لم يتغيّر على القرص */
    private const CHECKED_FOR = 10;

    /** @var array<string, true>|null نسخٌ مفكوكةٌ لم تُمحَ. ولا شيءَ قبل أوّل نسخة */
    private static ?array $copies = null;

    /** حيث يُقرأ. ويُفتح طرفاه الآن @throws SealBroken */
    public static function at(string $path): string
    {
        if (! self::looksSealed($path)) return Sealing::on() && is_file($path) ? SealedStream::of($path) : $path;
        (new SealedFile($path))->ends();

        return SealedStream::of($path);
    }

    /**
     * **لمن يقدّمه:** يُقرأ ختمُه كلُّه قبل أن تخرج الترويسةُ ويُقيَّد تنزيلاً. بعدها لا يُقال «لا يُفتح»: يصل ناقصاً بردٍّ
     * يقول إنه كامل.
     *
     * @param ?string $sha256 بصمتُه يومَ حُفظ. ملفٌّ وُضع مكانَ غيره على القرص يُفتح ختمُه، وليس هو
     *
     * @throws SealBroken
     */
    public static function toServe(string $path, ?string $sha256 = null): string
    {
        $at = self::at($path);
        if ($at === $path) return $path;
        clearstatcache(true, $path);
        $on = stat($path) ?: [];
        $is = Cache::remember('kept-file:' . hash('sha256', implode('|', [$path, $on['ino'] ?? 0, $on['size'] ?? 0, $on['mtime'] ?? 0, $on['ctime'] ?? 0])), now()->addMinutes(self::CHECKED_FOR), fn () => (string) hash_file('sha256', $at));
        self::mustBe($sha256, $is);

        return $at;
    }

    /** طولُ محتواه لا طولُه على القرص. ويُعرف ولو لم يُفتح */
    public static function size(string $path): int
    {
        return (int) @filesize(self::looksSealed($path) ? SealedStream::of($path) : $path);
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
     * لبرنامجٍ لا يقرأ إلا ملفّاً على القرص (`pdftotext`، ومستورِدُ PDF): نسخةٌ مفكوكةٌ تُمحى بانتهائه.
     *
     * @template T
     * @param Closure(string): T $use
     * @return T
     *
     * @throws SealBroken
     */
    public static function plainly(string $path, Closure $use, ?string $sha256 = null): mixed
    {
        $copy = self::copy($path, $sha256);

        try {
            return $use($copy ?? $path);
        } finally {
            if ($copy !== null) self::drop($copy);
        }
    }

    /**
     * نسخةٌ مفكوكةٌ لا يقرؤها غيرُ مستخدم الخادم، يمحوها من أخذها بـ{@see drop}. ولا شيءَ إن كان يُقرأ بمساره.
     *
     * @throws SealBroken
     */
    public static function copy(string $path, ?string $sha256 = null): ?string
    {
        if (! self::looksSealed($path) && ! Sealing::on()) return null;
        $from = @fopen(SealedStream::of($path), 'rb');
        if ($from === false) throw new RuntimeException('تعذّرت قراءةُ الملفّ المحفوظ');
        [$copy, $to] = self::fresh();

        try {
            $digest = hash_init('sha256');
            foreach (self::pieces($from) as $piece) {
                hash_update($digest, $piece);
                if (fwrite($to, $piece) !== strlen($piece)) throw new RuntimeException('لم تُكتب نسخةُ الملفّ كاملة');
            }
            if (! fclose($to)) throw new RuntimeException('لم تُكتب نسخةُ الملفّ كاملة');
            self::mustBe($sha256, hash_final($digest));
        } catch (Throwable $e) {
            self::drop($copy);
            throw $e;
        } finally {
            fclose($from);
        }

        return $copy;
    }

    public static function drop(string ...$copies): void
    {
        foreach ($copies as $copy) {
            @unlink($copy);
            unset(self::$copies[$copy]);
        }
    }

    /** ما تركه طلبٌ قُتل وفي يده نسخةٌ أو حزمة: مستنداتٌ مقروءةٌ على القرص، فلا تبقى بعد يومها */
    public static function sweep(): int
    {
        $n = 0;
        foreach (glob(storage_path('app/' . Sealing::TEMPORARY) . '*') ?: [] as $left) {
            if (is_file($left) && filemtime($left) < time() - 86400 && @unlink($left)) $n++;
        }

        return $n;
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

    private static function looksSealed(string $path): bool
    {
        return SealedFile::resembles((string) SealedFile::head($path));
    }

    /** @throws SealBroken */
    private static function mustBe(?string $sha256, string $is): void
    {
        if (filled($sha256) && ! hash_equals($sha256, $is)) throw new SealBroken('ليس الملفَّ الذي حُفظ');
    }

    /**
     * في مجلّد التطبيق المؤقّت، فيمحوه الليلُ إن قُتل من فتحه. وفي مؤقّت الخادم إن تعذّر ذلك.
     *
     * @return array{0: string, 1: resource}
     */
    private static function fresh(): array
    {
        if (self::$copies === null) {
            self::$copies = [];
            register_shutdown_function(static fn () => self::drop(...array_keys(self::$copies ?? [])));
        }
        foreach ([storage_path('app/' . Sealing::TEMPORARY), sys_get_temp_dir() . '/'] as $folder) {
            if (! is_dir($folder)) @mkdir($folder, 0775, true);
            $file = @fopen($copy = $folder . 'kept-' . bin2hex(random_bytes(12)), 'xb');
            if ($file === false) continue;
            chmod($copy, 0600);
            self::$copies[$copy] = true;

            return [$copy, $file];
        }

        throw new RuntimeException('لا مكانَ لملفٍّ مؤقّتٍ على الخادم');
    }
}
