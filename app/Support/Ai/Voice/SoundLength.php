<?php

namespace App\Support\Ai\Voice;

/**
 * كم ثانيةً في هذا التسجيل، من بنيته لا ممّا يقوله العميل. وما لا يُعرف طولُه `null` لا صفر.
 *
 * الأصلُ حدَّ التسجيلَ بحجمه وحدَه (٤٠ كيلوبايت للثانية)، وتسجيلٌ جيّدُ الضغط يمرّ من ذلك وهو عشرون دقيقة.
 * والصيغُ أربعٌ يكتبها المتصفّحُ والهاتف: WebM وOgg وMP4 وWAV.
 */
final class SoundLength
{
    /** كم عنصراً يُقرأ من ملفٍّ واحد: ملفٌّ مصنوعٌ لا يشغل الخادم */
    private const MOST = 200_000;

    private int $n = 0;

    /** @var array<int, int> وحداتُ الثانية لكلِّ مسار */
    private array $time = [];

    /** @var array<int, int> طولُ العيّنة المكتوبُ لكلِّ مسار */
    private array $default = [];

    /** @var array<int, int> مجموعُ مقاطع كلِّ مسار */
    private array $sum = [];

    private float $long = 0.0;

    private int $track = 0;

    private int $each = 0;

    private function __construct() {}

    public static function of(string $path): ?float
    {
        $b = (string) @file_get_contents($path);
        $s = match (true) {
            str_starts_with($b, "\x1a\x45\xdf\xa3") => self::webm($b),
            str_starts_with($b, 'OggS') => self::ogg($b),
            str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WAVE' => self::wav($b),
            substr($b, 4, 4) === 'ftyp' => self::mp4($b),
            default => null,
        };

        return $s !== null && is_finite($s) && $s > 0 ? $s : null;
    }

    private static function wav(string $b): ?float
    {
        $rate = null;
        for ($at = 12, $n = 0; $at + 8 <= strlen($b) && $n < self::MOST; $n++) {
            $size = self::uint(strrev(substr($b, $at + 4, 4)));
            if (substr($b, $at, 4) === 'fmt ' && $at + 24 <= strlen($b)) $rate = self::uint(strrev(substr($b, $at + 16, 4)));
            // من يكتب وهو يسجّل يترك الحجمَ صفراً أو أقصاه: يُقاس بما وصل
            if (substr($b, $at, 4) === 'data') return $rate ? (strlen($b) - $at - 8) / $rate : null;
            $at += 8 + $size + $size % 2;
        }

        return null;
    }

    private static function ogg(string $b): ?float
    {
        [$rate, $last, $sum] = [null, 0, 0.0];
        for ($at = 0, $n = 0; $at + 27 <= strlen($b) && $n < self::MOST; $n++) {
            if (substr($b, $at, 4) !== 'OggS') return null;
            $parts = ord($b[$at + 26]);
            $body = $at + 27 + $parts;
            if (ord($b[$at + 5]) & 2) {   // مقطعٌ جديد: يُجمع إلى ما قبله
                if ($rate !== null) $sum += $last / $rate;
                $last = 0;
                $rate = match (true) {
                    substr($b, $body, 8) === 'OpusHead' => 48000,
                    substr($b, $body, 7) === "\x01vorbis" => self::uint(strrev(substr($b, $body + 12, 4))) ?: null,
                    default => null,
                };
                if ($rate === null) return null;
            }
            $place = substr($b, $at + 6, 8);
            if ($place !== str_repeat("\xff", 8)) $last = max($last, self::uint(strrev($place)));
            $at = $body + array_sum(array_map('ord', $parts ? str_split(substr($b, $at + 27, $parts)) : []));
        }

        return $rate === null ? null : $sum + $last / $rate;
    }

    /** وقتُ آخرِ مقطعٍ في الملف: المتصفّحُ يكتب WebM ولا يكتب طولَه في رأسه */
    private static function webm(string $b): ?float
    {
        [$scale, $written, $cluster, $last] = [1_000_000, 0.0, 0, null];
        for ($at = 0, $n = 0; $at < strlen($b) && $n < self::MOST; $n++) {
            [$id, $at] = self::vint($b, $at, true);
            [$size, $at] = self::vint($b, $at, false);
            if ($id === null) return null;
            if (in_array($id, [0x18538067, 0x1549A966, 0x1F43B675, 0xA0], true)) continue;   // يُقرأ ما بداخله
            if ($size === null) return null;
            $v = substr($b, $at, min($size, 8));
            if ($id === 0x2AD7B1) $scale = self::uint($v) ?: $scale;
            if ($id === 0x4489) $written = (float) (strlen($v) === 4 ? unpack('G', $v)[1] : (strlen($v) === 8 ? unpack('E', $v)[1] : 0));
            if ($id === 0xE7) $cluster = self::uint($v);
            if ($id === 0xA3 || $id === 0xA1) {
                [, $to] = self::vint($b, $at, false);
                $off = self::uint(substr($b, $to, 2));
                $last = max($last ?? 0, $cluster + ($off > 32767 ? $off - 65536 : $off));
            }
            $at += $size;
        }

        return $last === null ? null : max($written, $last) * $scale / 1_000_000_000;
    }

    /** @return array{0: ?int, 1: int} القيمةُ وما بعدها. و`null` لحجمٍ لم يُكتب */
    private static function vint(string $b, int $at, bool $id): array
    {
        $first = ord($b[$at] ?? "\0");
        for ($len = 1; $len <= 8 && ! ($first & (0x80 >> ($len - 1))); $len++);
        if ($len > 8 || $at + $len > strlen($b)) return [null, strlen($b)];
        $v = $id ? $first : $first & (0xFF >> $len);
        $all = $v === (0xFF >> $len);
        for ($i = 1; $i < $len; $i++) {
            $c = ord($b[$at + $i]);
            $all = $all && $c === 0xFF;
            $v = ($v << 8) | $c;
        }

        return [! $id && $all ? null : $v, $at + $len];
    }

    /** الأطولُ من المكتوب في رأسه ومن مجموع مقاطعه: الهاتفُ يكتب الأوّل، والمتصفّحُ يكتب الثاني */
    private static function mp4(string $b): ?float
    {
        $s = new self;
        $s->boxes($b, 0, strlen($b), 0);
        foreach ($s->sum as $track => $units) {
            if (($s->time[$track] ?? 0) > 0) $s->long = max($s->long, $units / $s->time[$track]);
            elseif ($units > 0) return null;
        }

        return $s->n >= self::MOST ? null : $s->long;
    }

    private function boxes(string $b, int $at, int $end, int $deep): void
    {
        while ($at + 8 <= $end && ++$this->n < self::MOST) {
            $size = self::uint(substr($b, $at, 4));
            $head = 8;
            if ($size === 1) [$size, $head] = [self::uint(substr($b, $at + 8, 8)), 16];
            $stop = $size === 0 ? $end : min($end, $at + $size);
            if ($stop < $at + $head) return;
            $in = $at + $head;
            $v = ord($b[$in] ?? "\0");
            $flags = self::uint(substr($b, $in + 1, 3));
            switch (substr($b, $at + 4, 4)) {
                case 'moov': case 'trak': case 'mdia': case 'mvex': case 'moof': case 'traf':
                    if ($deep < 6) $this->boxes($b, $in, $stop, $deep + 1);
                    break;
                case 'tkhd': $this->track = self::uint(substr($b, $in + ($v ? 20 : 12), 4)); break;
                case 'mvhd': case 'mdhd':
                    $time = self::uint(substr($b, $in + ($v ? 20 : 12), 4));
                    $long = substr($b, $in + ($v ? 24 : 16), $v ? 8 : 4);
                    if (substr($b, $at + 4, 4) === 'mdhd') $this->time[$this->track] = $time;
                    if ($time > 0 && trim($long, "\xff") !== '') $this->long = max($this->long, self::uint($long) / $time);
                    break;
                case 'trex': $this->default[self::uint(substr($b, $in + 4, 4))] = self::uint(substr($b, $in + 12, 4)); break;
                case 'tfhd':
                    $this->track = self::uint(substr($b, $in + 4, 4));
                    $this->each = $flags & 8 ? self::uint(substr($b, $in + 8 + ($flags & 1 ? 8 : 0) + ($flags & 2 ? 4 : 0), 4)) : ($this->default[$this->track] ?? 0);
                    break;
                case 'trun':
                    $count = self::uint(substr($b, $in + 4, 4));
                    $add = $count * $this->each;
                    if ($flags & 0x100) {
                        $row = 4 * (1 + (int) (bool) ($flags & 0x200) + (int) (bool) ($flags & 0x400) + (int) (bool) ($flags & 0x800));
                        $first = $in + 8 + ($flags & 1 ? 4 : 0) + ($flags & 4 ? 4 : 0);
                        for ($add = 0, $i = 0; $i < $count && $first + $i * $row + 4 <= $stop; $i++) $add += self::uint(substr($b, $first + $i * $row, 4));
                    }
                    $this->sum[$this->track] = ($this->sum[$this->track] ?? 0) + $add;
                    break;
            }
            $at = $stop;
        }
    }

    /** عددٌ بلا إشارة، أكبرُ خانتيه أوّلاً */
    private static function uint(string $raw): int
    {
        $v = 0;
        foreach ($raw === '' ? [] : str_split(substr($raw, -7)) as $c) $v = ($v << 8) | ord($c);

        return $v;
    }
}
