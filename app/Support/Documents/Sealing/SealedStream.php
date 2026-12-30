<?php

namespace App\Support\Documents\Sealing;

use RuntimeException;

/**
 * **ملفٌّ مختومٌ يُقرأ كأيِّ ملف.** `lhsealed://` ثم المسارُ يُعطى لـ`fopen` و`filesize` و`mime_content_type`
 * و`response()->file()`، فيرى كلٌّ منها المحتوى وطولَه، وتصحّ ترويسةُ Range بلا كلمةٍ عن الختم في الشاشات.
 *
 * وما لم يُختم بعدُ يُقرأ هنا كما هو: يُحكم عليه لحظةَ يُفتح لا لحظةَ يُطلب، فمن خُتم ملفُّه بين تحضير الردّ وإرساله
 * يصله المستند.
 *
 * القراءةُ وحدَها، والمفكوكُ قطعةٌ واحدةٌ في الذاكرة لا على القرص. ولا يقرأ منه برنامجٌ آخر (`pdftotext`، وفاتحُ
 * ZIP): لذلك {@see KeptFile::plainly}.
 */
final class SealedStream
{
    private const SCHEME = 'lhsealed';

    /** @var resource|null يضعه PHP */
    public $context;

    private ?SealedFile $sealed = null;

    /** @var resource|null ملفٌّ لم يُختم */
    private $plain = null;

    private int $at = 0;

    private int $held = -1;

    private string $part = '';

    /** المسارُ الذي يُقرأ منه ما خُتم هناك */
    public static function of(string $path): string
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) stream_wrapper_register(self::SCHEME, self::class);

        return self::SCHEME . '://' . $path;
    }

    public function stream_open(string $url, string $mode): bool
    {
        $file = in_array(rtrim($mode, 'b'), ['r'], true) ? @fopen(self::real($url), 'rb') : false;
        if ($file === false) return false;
        $this->sealed = SealedFile::in($file);
        if ($this->sealed === null) $this->plain = $file;

        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->sealed === null) {
            $read = fread($this->plain, $count);

            return $read === false ? throw new RuntimeException('انقطعت قراءةُ الملفّ قبل آخره') : $read;
        }
        if ($this->stream_eof()) return '';
        $number = intdiv($this->at, SealedFile::PART);
        if ($number !== $this->held) [$this->part, $this->held] = [$this->sealed->part($number), $number];
        $read = substr($this->part, $this->at - $number * SealedFile::PART, $count);
        $this->at += strlen($read);

        return $read;
    }

    public function stream_eof(): bool
    {
        return $this->sealed === null ? feof($this->plain) : $this->at >= $this->sealed->length;
    }

    public function stream_tell(): int
    {
        return $this->sealed === null ? (int) ftell($this->plain) : $this->at;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        if ($this->sealed === null) return fseek($this->plain, $offset, $whence) === 0;
        $to = $offset + match ($whence) {
            SEEK_CUR => $this->at,
            SEEK_END => $this->sealed->length,
            default => 0,
        };
        if ($to < 0) return false;
        $this->at = $to;

        return true;
    }

    /** @return array<array-key, int> */
    public function stream_stat(): array
    {
        return $this->sealed === null ? (fstat($this->plain) ?: []) : self::sized([], $this->sealed->length);
    }

    /** @return array<array-key, int>|false */
    public function url_stat(string $url): array|false
    {
        $stat = @stat(self::real($url));
        $file = $stat !== false && ($stat['mode'] & 0170000) === 0100000 ? @fopen(self::real($url), 'rb') : false;
        if ($file === false) return $stat;   // لا شيءَ هناك، أو مجلّد

        try {
            $sealed = SealedFile::in($file);

            return self::sized($stat, $sealed === null ? (int) (fstat($file)['size'] ?? 0) : $sealed->length);
        } catch (SealBroken) {
            return false;
        }
    }

    /** لا شيءَ يُضبط، ولا مقبضَ ملفٍّ عاديٍّ يُعطى. تُسألان فيقال «لا» بلا تحذير */
    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_cast(): bool
    {
        return false;
    }

    private static function real(string $url): string
    {
        return substr($url, strlen(self::SCHEME . '://'));
    }

    /**
     * @param array<array-key, int> $stat
     * @return array<array-key, int>
     */
    private static function sized(array $stat, int $length): array
    {
        $stat[7] = $stat['size'] = $length;

        return $stat;
    }
}
