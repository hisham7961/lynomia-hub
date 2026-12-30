<?php

namespace App\Support\Security\Scanning;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Scanning/ClamAvScanner.php
 *
 * يسأل ClamAV بلغة خادمه (`clamd(8)`): تُرسل البايتاتُ ولا يُرسل مسار، فلا يحتاج الفاحصُ قرصَنا ولا يعرف
 * أين يُحفظ الملف. وجوابان وحدَهما كلمة: «لم أجد شيئاً»، وما سمّاه. وكلُّ ما عداهما، والصمت، ليس كلمة.
 *
 * لا تعميةَ في تلك اللغة، فلا يُرسل ملفٌّ إلى عنوانٍ يستطيع أحدٌ من الخارج أن يقف أمامه.
 */
final readonly class ClamAv implements FileScanner
{
    private const PORT = 3310;

    private const SECONDS_TO_CONNECT = 3;

    private const CHUNK = 65536;

    /** ما جاوز حدّاً من حدوده فتركه أو ترك بعضَه. ليس مما وجده، ولا هو سليم */
    private const LEFT = 'Heuristics.Limits.Exceeded';

    /** أكثرُ مما يقبله `MaxRecursion` في إعداده، وهو مئة */
    private const TOO_DEEP = 120;

    /** أطولُ مما يعمل خادمُه على ملفٍّ قبل أن يتركه، وهو دقيقتان */
    private const PATIENCE = 150;

    /**
     * ما لا يبلغه الغريب: مقبسٌ على الخادم نفسِه، أو عنوانٌ من النطاقات الخاصة، أو اسمٌ لا يُسجَّل على الإنترنت العام.
     * والاسمُ يبدأ بحرف: `134744072` عنوانٌ عامٌّ مكتوبٌ رقماً واحداً.
     */
    public const ADDRESS_RE = '~^(?:/(?!.*\.\.)[\w./-]+'
        . '|(?:127(?:\.\d{1,3}){3}|10(?:\.\d{1,3}){3}|192\.168(?:\.\d{1,3}){2}|172\.(?:1[6-9]|2\d|3[01])(?:\.\d{1,3}){2}|\[::1\]'
        . '|[a-z](?:[a-z0-9-]*[a-z0-9])?(?:(?:\.[a-z0-9-]+)*\.(?:local|internal|localdomain|home\.arpa|lan|intranet))?)(?::\d{1,5})?)$~i';

    /** @param string $address مقبسٌ على الخادم نفسِه `/run/clamav/clamd.ctl`، أو `host` أو `host:port` على شبكةٍ خاصة */
    public function __construct(private string $address, private int $seconds = self::PATIENCE) {}

    public function scan(string $path): ScanVerdict
    {
        // أوّلاً: الكلمةُ تسمّي التعريفاتِ التي قيلت بها، والخادمُ الغائبُ يُعرف في ثوانٍ لا بعد الملفّ كلِّه
        $about = $this->about();
        if ($about === null) return ScanVerdict::silent();

        $reply = $this->ask('INSTREAM', $path);
        if ($reply === 'stream: OK') return ScanVerdict::clean($about['engine'], $about['version']);
        $found = $reply !== null && preg_match('/^stream: (.+) FOUND$/s', $reply, $m) === 1 ? $m[1] : null;
        if ($found !== null && ! str_starts_with($found, self::LEFT)) return ScanVerdict::infected($about['engine'], $found, $about['version']);
        if ($found !== null || str_contains((string) $reply, 'size limit exceeded')) return ScanVerdict::tooLarge($about['engine'], $about['version']);

        return ScanVerdict::silent();
    }

    /** `ClamAV 1.4.7/27500/Tue Dec 22 09:14:02 2026`: البرنامجُ وتعريفاتُه ويومُها */
    public function about(): ?array
    {
        $reply = $this->ask('VERSION');

        return $reply !== null && preg_match('/^(ClamAV) (\S.*)$/', $reply, $m) === 1 ? ['engine' => $m[1], 'version' => trim($m[2])] : null;
    }

    /**
     * بإعداده الأصليّ يقول `clamd` «OK» عمّا جاوز `MaxFileSize` ولم ينظر فيه، ولا يقول ذلك إلا مع `AlertExceedsMax yes`.
     * ولا سؤالَ يُجاب عنه بالإعداد، فيُرسل إليه أرشيفٌ في أرشيفٍ أعمقُ من حدّه، حجمُه بضعةَ عشرَ كيلوبايت.
     */
    public function tellsWhatItLeft(): bool
    {
        $b = 'x';
        for ($i = 0; $i < self::TOO_DEEP; $i++) {
            $h = pack('vvvVVVVvv', 20, 0, 0, 0, crc32($b), strlen($b), strlen($b), 1, 0);
            $b = "PK\x03\x04{$h}a{$b}PK\x01\x02" . pack('v', 20) . $h . pack('vvvVV', 0, 0, 0, 0, 0) . "aPK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, 47, 31 + strlen($b), 0);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'deep');
        try {
            return file_put_contents($path, $b) !== false && $this->scan($path)->state === ScanVerdict::TOO_LARGE;
        } finally {
            @unlink($path);
        }
    }

    private static function tcp(string $address): string
    {
        return 'tcp://' . $address . (preg_match('/:\d+$/', $address) === 1 && ! str_ends_with($address, ']') ? '' : ':' . self::PORT);
    }

    /** سؤالٌ واحدٌ على وصلةٍ واحدة، ووراءه ملفٌّ إن وُجد. ولا شيءَ حين لا يعود جواب */
    private function ask(string $command, ?string $path = null): ?string
    {
        if (preg_match(self::ADDRESS_RE, $this->address) !== 1) return null;
        $until = microtime(true) + $this->seconds;
        $line = @stream_socket_client(str_starts_with($this->address, '/') ? 'unix://' . $this->address : self::tcp($this->address),
            $code, $why, min(self::SECONDS_TO_CONNECT, $this->seconds));
        if ($line === false) return null;

        try {
            if (! self::send($line, 'z' . $command . "\0", $until)) return null;
            // إن انقطع الإرسالُ فقد يكون قال السببَ قبل أن يكفَّ عن السماع
            if ($path !== null && ! self::sendFile($line, $path, $until)) return self::hear($line, min($until, microtime(true) + self::SECONDS_TO_CONNECT));

            return self::hear($line, $until);
        } finally {
            fclose($line);
        }
    }

    /** @param resource $line */
    private static function sendFile($line, string $path, float $until): bool
    {
        $file = @fopen($path, 'rb');
        if ($file === false) return false;
        try {
            while (! feof($file)) {
                $part = fread($file, self::CHUNK);
                if ($part === false || ($part !== '' && ! self::send($line, pack('N', strlen($part)) . $part, $until))) return false;
            }
        } finally {
            fclose($file);
        }

        return self::send($line, pack('N', 0), $until);
    }

    /** @param resource $line */
    private static function send($line, string $bytes, float $until): bool
    {
        while ($bytes !== '') {
            if (! self::allow($line, $until)) return false;
            $sent = @fwrite($line, $bytes);
            if ($sent === false || $sent === 0) return false;
            $bytes = substr($bytes, $sent);
        }

        return true;
    }

    /** @param resource $line نصفُ جوابٍ ليس جواباً */
    private static function hear($line, float $until): ?string
    {
        $heard = '';
        while (! str_contains($heard, "\0") && strlen($heard) < 4096) {
            if (! self::allow($line, $until)) return null;
            $part = @fread($line, 4096);
            if ($part === false || $part === '') return null;
            $heard .= $part;
        }

        return trim(explode("\0", $heard)[0]);
    }

    /** @param resource $line ما بقي من الوقت للخطوة التالية */
    private static function allow($line, float $until): bool
    {
        $left = $until - microtime(true);

        return $left > 0 && stream_set_timeout($line, (int) $left, (int) (($left - floor($left)) * 1_000_000));
    }
}
