<?php

namespace App\Support\Documents\Sealing;

use Generator;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/SealedFile.php
 *
 * **كيف يُختم ملفٌّ كبيرٌ بمفتاح التطبيق: قطعةً قطعة.** مُشفِّرُ الإطار يحمل الملفَّ في الذاكرة مرّتين
 * ويطيله قرابةَ الضعف، وذلك يصلح لورقةٍ لا لعقدٍ مصوَّر.
 *
 * على القرص: العلامةُ، ثم مِلحٌ، ثم القطعُ ومع كلٍّ وسمُها (AES-256-GCM). ومفتاحُ الملفِّ يُشتقّ من مفتاح
 * التطبيق وملحِه، فلا ملفّان بمفتاحٍ واحد. والقطعةُ تُختم برقمها وبأنّها الأخيرةُ أو لا: ما غُيّر أو نُقل
 * أو حُذف أو أُضيف لا يُفتح، ولا ملفٌّ ضاع آخرُه.
 *
 * وما زيد هنا: كلُّ قطعةٍ تُفتح وحدَها ({@see part})، فمن طلب وسطَ ملفٍّ (ترويسة Range) لا يُفكّ له ما قبله.
 */
final class SealedFile
{
    /** بها يبدأ الملفُّ المختوم. وما بدأ بها أو بما يشبهها من غيره لا يُكتب على القرص إلا مختوماً ({@see SealedDisk}) */
    private const MARK = "LHSEAL1\n";

    /** كم يُقرأ من أوّل الملفّ لتُعرف */
    public const MARKED = 8;

    private const CIPHER = 'aes-256-gcm';

    private const SALT = 32;

    private const TAG = 16;

    /** ما يُختم في المرّة، فما يكون منه في الذاكرة */
    public const PART = 1 << 18;

    /** ما قبل القطع: العلامةُ والمِلح */
    private const HEAD = 40;

    /** لِمَ هذا المفتاحُ المشتقّ، فلا يكون مفتاحَ شيءٍ آخر */
    private const PURPOSE = 'lynomia hub, sealed file, 1';

    /** طولُ ما في داخله */
    public readonly int $length;

    private readonly int $parts;

    /** @var resource */
    private $file;

    /** @var list<string> مفاتيحُ الملفّ من مفاتيح التطبيق، والقائمُ أوّلُها */
    private array $keys;

    /** أيُّها فتحه، ولا يُعرف قبل أوّل قطعة */
    private ?int $by = null;

    /**
     * @param string|resource $from مسارُه، أو مقبضُه من أوّله
     * @param list<string>|null $keys مفاتيحُ التطبيق كلُّها ما لم تُسمَّ
     *
     * @throws SealBroken
     */
    public function __construct($from, ?array $keys = null)
    {
        $file = is_string($from) ? @fopen($from, 'rb') : $from;
        $head = $file === false ? '' : (string) stream_get_contents($file, self::HEAD);
        if ($file === false || strlen($head) !== self::HEAD || ! str_starts_with($head, self::MARK)) throw new SealBroken('الملفُّ ليس مختوماً، أو لا يُقرأ');

        $body = (int) (fstat($file)['size'] ?? 0) - self::HEAD;
        $this->parts = intdiv($body + self::PART + self::TAG - 1, self::PART + self::TAG);
        // ما قُصّ في غير موضع قطعة. وما قُصّ في موضعها يسقط عند فتح آخره: خُتم ولم يكن الأخير
        if ($body < self::TAG || $body - ($this->parts - 1) * (self::PART + self::TAG) < self::TAG) throw new SealBroken('الملفُّ المختومُ مقصوص');

        $this->length = $body - $this->parts * self::TAG;
        $this->file = $file;
        $this->keys = array_map(fn (string $k) => self::keyOf($k, substr($head, strlen(self::MARK))), $keys ?? Crypt::getAllKeys());
    }

    /**
     * ما في مقبضٍ مفتوح: مختومٌ يُفكّ، ولا شيءَ إن كان مقروءاً. الحكمُ والقراءةُ من مقبضٍ واحد، فلا يحلّ المختومُ محلَّ
     * المقروء بينهما فيخرج معمّاه كأنه المستند.
     *
     * @param resource $file من أوّله
     *
     * @throws SealBroken تلفت علامتُه
     */
    public static function in($file): ?self
    {
        $head = (string) stream_get_contents($file, self::MARKED);
        rewind($file);

        return self::resembles($head) ? new self($file) : null;
    }

    /** أهو مختوم؟ من أوّله لا من اسمه */
    public static function is(string $path): bool
    {
        return self::head($path) === self::MARK;
    }

    /** أوّلُ الملفّ الذي تُعرف منه العلامة، ولا شيءَ إن لم يُقرأ */
    public static function head(string $path): ?string
    {
        $file = @fopen($path, 'rb');
        if ($file === false) return null;
        $head = (string) @stream_get_contents($file, self::MARKED);
        $empty = $head === '' && (fstat($file)['size'] ?? 0) > 0;
        fclose($file);

        return $empty ? null : $head;
    }

    /** أهذا أوّلُ ملفٍّ مختوم، أو كان أوّلَه وتلف بعضُه؟ أكثرُ العلامة في مكانها يكفي: مختومٌ تلف، لا مستندٌ مقروء */
    public static function resembles(string $head): bool
    {
        for ($same = $i = 0; $i < self::MARKED; $i++) $same += (int) (($head[$i] ?? '') === self::MARK[$i]);

        return $same > self::MARKED / 2;
    }

    /**
     * @param iterable<string> $content قطعاً بأيِّ طول
     * @param resource $to
     * @return array{sha256: string, bytes: int} للمحتوى لا لما كُتب
     */
    public static function seal(iterable $content, $to): array
    {
        $salt = random_bytes(self::SALT);
        $key = self::keyOf(Crypt::getKey(), $salt);
        $digest = hash_init('sha256');
        [$bytes, $number, $waiting] = [0, 0, ''];

        self::write($to, self::MARK . $salt);
        foreach ($content as $piece) {
            hash_update($digest, $piece);
            $bytes += strlen($piece);
            $waiting .= $piece;
            // ما عُرف أنه ليس الآخرَ وحدَه: الأخيرةُ تُختم أخيرةً
            while (strlen($waiting) > self::PART) {
                self::write($to, self::sealed(substr($waiting, 0, self::PART), $key, $number++, false));
                $waiting = substr($waiting, self::PART);
            }
        }
        self::write($to, self::sealed($waiting, $key, $number, true));

        return ['sha256' => hash_final($digest), 'bytes' => $bytes];
    }

    /** ما في القطعة `$number`، ولا يخرج منه شيءٌ قبل أن يُفحص ختمُها. وما بعد الأخيرة فراغ @throws SealBroken */
    public function part(int $number): string
    {
        if ($number >= $this->parts) return '';
        fseek($this->file, self::HEAD + $number * (self::PART + self::TAG));
        $sealed = (string) stream_get_contents($this->file, self::PART + self::TAG);
        foreach (strlen($sealed) < self::TAG ? [] : ($this->by === null ? array_keys($this->keys) : [$this->by]) as $by) {
            $content = openssl_decrypt(substr($sealed, 0, -self::TAG), self::CIPHER, $this->keys[$by], OPENSSL_RAW_DATA, self::nonce($number, $number === $this->parts - 1), substr($sealed, -self::TAG));
            if ($content !== false) {
                $this->by = $by;

                return $content;
            }
        }

        throw new SealBroken('ختمُ الملفِّ لا يُفتح');
    }

    /** أيُفتح طرفاه؟ ما ضاع آخرُه يُعرف بلا قراءته كلِّه @throws SealBroken */
    public function ends(): void
    {
        $this->part(0);
        $this->part($this->parts - 1);
    }

    /** @return Generator<int, string> @throws SealBroken */
    public function content(): Generator
    {
        for ($n = 0; $n < $this->parts; $n++) yield $this->part($n);
    }

    /** أخُتم بمفتاحٍ سابق، فيلزمه ختمٌ جديد؟ */
    public function underOlderKey(): bool
    {
        if ($this->by === null) $this->part(0);

        return $this->by !== 0;
    }

    private static function sealed(string $content, string $key, int $number, bool $last): string
    {
        $tag = '';
        $sealed = openssl_encrypt($content, self::CIPHER, $key, OPENSSL_RAW_DATA, self::nonce($number, $last), $tag, '', self::TAG);
        if ($sealed === false) throw new RuntimeException('تعذّر ختمُ الملف');

        return $sealed . $tag;
    }

    /** لا يتكرّر تحت مفتاحٍ واحد: المفتاحُ لملفٍّ واحد، والرقمُ لقطعةٍ منه */
    private static function nonce(int $number, bool $last): string
    {
        return pack('x3J', $number) . ($last ? "\1" : "\0");
    }

    private static function keyOf(string $key, string $salt): string
    {
        return hash_hkdf('sha256', $key, 32, self::PURPOSE, $salt);
    }

    /** @param resource $to */
    private static function write($to, string $bytes): void
    {
        for ($done = 0; $done < strlen($bytes); $done += $written) {
            $written = fwrite($to, substr($bytes, $done));
            if ($written === false || $written === 0) throw new RuntimeException('لم يُكتب الملفُّ المختومُ كاملاً');
        }
    }
}
