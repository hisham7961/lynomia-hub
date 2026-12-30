<?php

namespace App\Support\Documents\Sealing;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\LocalFilesystemAdapter as LaravelDisk;
use Illuminate\Support\Arr;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathPrefixer;
use RuntimeException;

/**
 * **القرصُ الخاصّ: يختم ما يُكتب فيه من مستندات، ويقرأ المختومَ والمقروءَ بلا سؤال.**
 *
 * مكانُه تحت `Storage::disk('local')`، فلا بابَ رفعٍ يُنسى: كلُّ `store()` و`put()` القائمِ والقادم يمرّ به.
 * والقراءةُ بعلامة الملفّ لا بالإعداد: من أطفأ الختمَ يقرأ ما خُتم، ومن شغّله يقرأ ما لم يُختم.
 * ومن يفتح `Storage::path()` بيده يمرّ بـ{@see KeptFile}.
 *
 * ولهذا لا يُكتب مقروءاً مستندٌ أوّلُه كأوّل المختوم، ولو أُطفئ الختم: يُختم كما هو ويُفكّ إلى ما رُفع. وإلا قُرئ على أنه
 * مختومٌ تلف، أو رفعه من سرق نسخةَ القرص ففكّه له الخادم.
 */
final class SealedDisk implements FilesystemAdapter, ChecksumProvider
{
    private readonly PathPrefixer $at;

    /** القرصُ نفسُه بعين القارئ: كلُّ مسارٍ فيه يُفكّ وهو يُقرأ */
    private readonly LocalFilesystemAdapter $opened;

    public function __construct(private readonly LocalFilesystemAdapter $disk, string $root)
    {
        $this->at = new PathPrefixer($root, DIRECTORY_SEPARATOR);
        $this->opened = new LocalFilesystemAdapter(SealedStream::of($root), lazyRootCreation: true);
    }

    /** @param array<string, mixed> $config إعدادُ القرص في `config/filesystems.php` */
    public static function build(Application $app, array $config): LaravelDisk
    {
        /** @var LaravelDisk $plain */
        $plain = $app->make('filesystem')->createLocalDriver($config);
        /** @var LocalFilesystemAdapter $disk */
        $disk = $plain->getAdapter();
        $adapter = new self($disk, (string) $config['root']);

        return (new LaravelDisk(new Filesystem($adapter, Arr::only($config, ['directory_visibility', 'visibility'])), $adapter, $config))->diskName('local');
    }

    public function write(string $path, string $contents, Config $config): void
    {
        if (Sealing::covers($path) && (Sealing::on() || SealedFile::resembles($contents))) {
            $this->seal($path, [$contents], $config);
        } else {
            $this->disk->write($path, $contents, $config);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        if (! Sealing::covers($path)) {
            $this->disk->writeStream($path, $contents, $config);

            return;
        }
        [$head, $contents] = self::peek($contents);
        if (Sealing::on() || SealedFile::resembles($head)) {
            $this->seal($path, KeptFile::pieces($contents), $config);
        } else {
            $this->disk->writeStream($path, $contents, $config);
        }
    }

    public function read(string $path): string
    {
        return $this->reader($path)->read($path);
    }

    public function readStream(string $path)
    {
        return $this->reader($path)->readStream($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->reader($path)->mimeType($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->reader($path)->fileSize($path);
    }

    public function checksum(string $path, Config $config): string
    {
        return $this->reader($path)->checksum($path, $config);
    }

    public function fileExists(string $path): bool
    {
        return $this->disk->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        return $this->disk->directoryExists($path);
    }

    public function delete(string $path): void
    {
        $this->disk->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->disk->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->disk->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->disk->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->disk->visibility($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->disk->lastModified($path);
    }

    /** الأطوالُ هنا كما هي على القرص: لا يُفتح كلُّ ملفٍّ في مجلّدٍ ليُسرد */
    public function listContents(string $path, bool $deep): iterable
    {
        return $this->disk->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->disk->move($source, $destination, $config);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->disk->copy($source, $destination, $config);
    }

    private function reader(string $path): LocalFilesystemAdapter
    {
        $sealed = Sealing::mayHold($path) && (Sealing::on() || SealedFile::resembles((string) SealedFile::head($this->at->prefixPath($path))));

        return $sealed ? $this->opened : $this->disk;
    }

    /**
     * أوّلُ ما سيُكتب، والمقبضُ كما كان. وما لا يُرجع فيه إلى أوّله يُنقل إلى ما يُرجع فيه.
     *
     * @param resource $contents
     * @return array{0: string, 1: resource}
     */
    private static function peek($contents): array
    {
        if (! stream_get_meta_data($contents)['seekable']) {
            $whole = fopen('php://temp/maxmemory:' . (1 << 21), 'w+b');
            if ($whole === false || stream_copy_to_stream($contents, $whole) === false) throw new RuntimeException('لم يُقرأ الملفُّ المرفوع كاملاً');
            rewind($whole);
            $contents = $whole;
        }
        $at = (int) ftell($contents);
        $head = (string) stream_get_contents($contents, SealedFile::MARKED);
        fseek($contents, $at);

        return [$head, $contents];
    }

    /**
     * يُختم بجانبه ثم يحلّ محلَّه: من يقرؤه الآن لا يقع على نصفه، وإن تعذّر الختمُ لم يُحفظ شيءٌ ووقف الرفعُ بخطئه.
     *
     * @param iterable<string> $content
     */
    private function seal(string $path, iterable $content, Config $config): void
    {
        $beside = Resealing::beside($path);
        $this->disk->write($beside, '', $config);   // المجلّدُ والإذنُ كما يضبطهما القرص
        $to = fopen($this->at->prefixPath($beside), 'wb');

        try {
            if ($to === false) throw new RuntimeException('تعذّر فتحُ ملفّ الختم');
            SealedFile::seal($content, $to);
            if (! fclose($to)) throw new RuntimeException('لم يُكتب الملفُّ المختومُ كاملاً');
            $this->disk->move($beside, $path, $config);
        } finally {
            $this->disk->delete($beside);
        }
    }
}
