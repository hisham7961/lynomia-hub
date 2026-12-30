<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Support\Connect\Reading\TemporaryFolder;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Documents\Sealing\SealBroken;
use App\Support\Documents\Sealing\SealedFile;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ملفُّ الاستيراد بين النظر فيه وإدخاله: مختوماً في القرص الخاصّ ساعةً، ثم يُمحى ويُكتب أنّه مُحي. ويُفتح لعملٍ واحدٍ في كلِّ
 * مرّة، في مجلّدٍ يذهب مع انتهائه.
 *
 * يُختم دائماً، ولو كان ختمُ المستندات مطفأً: كشفُ بنكٍ لا يبقى نصّاً على قرصٍ ولو ساعة، ولا يضيع شيءٌ بضياع المفتاح فمن
 * أحضره أحضره ثانية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/ForAWhile.php
 */
final class ForAWhile
{
    public const MINUTES = 60;

    public const FOLDER = 'connect-files';

    /** @return string أين يقف على القرص الخاصّ */
    public function put(string $company, string $from): string
    {
        $path = implode('/', [self::FOLDER, $company, strtolower((string) Str::ulid())]);
        self::disk()->makeDirectory(dirname($path));
        $file = fopen(KeptFile::at($from), 'rb');
        $into = @fopen(self::disk()->path($path), 'xb');
        if ($file === false || $into === false) throw new RuntimeException('لا مكانَ لملفٍّ يُحفظ حيناً');

        try {
            SealedFile::seal(KeptFile::pieces($file), $into);
            if (! fflush($into)) throw new RuntimeException('لم يُكتب الملفُّ المختومُ كاملاً');
        } catch (\Throwable $why) {
            self::disk()->delete($path);

            throw $why;
        } finally {
            fclose($file);
            fclose($into);
        }

        return $path;
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $work  يُعطى أين يقف الملفُّ مفتوحاً، بالحروف التي يعرفها كلُّ قارئ
     * @return T
     *
     * @throws FileRefused
     */
    public function open(ConnectImport $import, Closure $work): mixed
    {
        if ($import->file_path === null || $import->kept_until?->isPast() === true || ! self::disk()->exists($import->file_path)) throw new FileRefused('no_longer_there');
        $kept = self::disk()->path($import->file_path);
        // ما ليس مختوماً هنا ليس ممّا وُضع هنا
        if (! SealedFile::is($kept)) throw new FileRefused('no_longer_there');

        return TemporaryFolder::during(static function (string $folder) use ($import, $kept, $work): mixed {
            $path = $folder . '/file';
            $into = fopen($path, 'xb');
            if ($into === false) throw new RuntimeException('لا مكانَ لملفٍّ يُفتح');

            try {
                $digest = hash_init('sha256');
                foreach ((new SealedFile($kept))->content() as $part) {
                    hash_update($digest, $part);
                    if (fwrite($into, $part) !== strlen($part)) throw new RuntimeException('لم يُفتح الملفُّ كاملاً');
                }
                // خُتم بمفتاحٍ لم يعد عندنا، أو تغيّر على القرص: يُحضَر ثانية
                if (! hash_equals($import->file_sha256, hash_final($digest))) throw new FileRefused('no_longer_there');
            } catch (SealBroken) {
                throw new FileRefused('no_longer_there');
            } finally {
                fclose($into);
            }

            if ($import->letters !== null) {
                LettersOfAFile::writeOver($path, $path . '.utf8', $import->letters);
                $path .= '.utf8';
            }

            return $work($path);
        });
    }

    /** يمحو ملفَّ استيرادٍ لم يعد ينتظره شيء، ويكتب أنّه مُحي. وما لم يُمحَ يبقى مذكوراً حتى يمحوه الأمرُ المجدول */
    public function drop(ConnectImport $import): bool
    {
        if ($import->file_path === null) return true;
        if (! $this->clear($import->file_path)) return false;

        // بالمسار الذي مُحي وحدَه: لا يُمحى خبرُ ملفٍّ حلّ مكانَه
        ConnectImport::query()->whereKey($import->id)->where('file_path', $import->file_path)->update(['file_path' => null, 'kept_until' => null, 'file_gone_at' => now()]);
        $import->refresh();

        return true;
    }

    /** ملفٌّ لا يذكره استيراد */
    public function clear(string $path): bool
    {
        self::disk()->delete($path);

        return ! self::disk()->exists($path);
    }

    /** @return list<string> ما على القرص لشركةٍ أو لها كلِّها، وما مضى عليه وقتٌ وحدَه */
    public function olderThan(int $hours): array
    {
        $before = now()->subHours($hours)->getTimestamp();

        return array_values(array_filter(self::disk()->allFiles(self::FOLDER), static fn (string $path): bool => self::disk()->lastModified($path) < $before));
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
