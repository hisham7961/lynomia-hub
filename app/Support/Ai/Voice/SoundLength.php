<?php

namespace App\Support\Ai\Voice;

/**
 * كم ثانيةً في هذا التسجيل، **ممّا سيُسمع منه لا ممّا كُتب في رأسه**: كلُّ حزمة Opus تقول طولَها بأوّلِ بايتٍ فيها، وكلُّ إطار AAC عددٌ
 * ثابتٌ من العيّنات، وWAV بايتاتُه على ما في العيّنة. ثم يُؤخذ الأطولُ منه ومن المكتوب. وما لا يُقاس `null`، ولا يُرسل.
 *
 * وجداولُ MP4 تقول كم عيّنةً فيه وأين كلٌّ منها: ما خالف فيها عددُ الإطارات الزمنَ المكتوب، أو بقي صوتٌ خارجها، يُردّ. وعيّنةُ AAC لا يُعرف
 * أن فيها إطاراً واحداً إلا بفكِّ ترميزها، فـ`most` تقول أطولَ ما يمكن أن يكون فيه، وبه يُحجز المال.
 *
 * يُقرأ ما يكتبه المتصفّحُ والهاتف: Opus في WebM وOgg وMP4، وAAC في MP4، وWAV غيرُ المضغوط. وغيرُها (Vorbis وADPCM وALAC…) لا يُقاس فيُردّ.
 *
 * الأصلُ حدَّ التسجيلَ بحجمه وحدَه (٤٠ كيلوبايت للثانية)، وتسجيلٌ جيّدُ الضغط يمرّ من ذلك وهو عشرون دقيقة.
 */
final class SoundLength
{
    /** كم عنصراً يُقرأ من ملفٍّ واحد: ملفٌّ مصنوعٌ لا يشغل الخادم */
    private const MOST = 200_000;

    /** ما لا يُعدّ صوتاً من الملف: أوصافُه. وما زاد كلامٌ مخبوءٌ لم يُقَس */
    private const OTHER_BYTES = 65_536;

    /** وفي MP4 لكلِّ عيّنةٍ حجمُها: لا يبقى إلا حشوٌ يسير */
    private const LOOSE_BYTES = 4_096;

    /** أصغرُ إطار AAC يمكن أن يُكتب: قناةٌ صامتة، ٣٢ بتّاً */
    private const LEAST_FRAME = 4;

    private const AAC_RATES = [96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050, 16000, 12000, 11025, 8000, 7350];

    private int $n = 0;

    private ?int $track = null;

    /** @var array<int, int> وحداتُ الثانية لكلِّ مسار */
    private array $time = [];

    /** @var array<int, array{0: int, 1: int}> طولُ العيّنة وحجمُها المكتوبان لكلِّ مسار */
    private array $default = [];

    /** @var array<int, int> مجموعُ مقاطع كلِّ مسار بوحداته */
    private array $sum = [];

    /** @var list<int> حجمُ كلِّ عيّنة، بترتيبها في الملف */
    private array $sizes = [];

    /** @var list<array{0: int, 1: int}> أين الصوتُ في الملف */
    private array $data = [];

    /** @var list<array{0: int, 1: int}> مقاطعُ العيّنات المتتالية: أين يبدأ كلٌّ منها، وكم فيه */
    private array $runs = [];

    /** @var list<int> */
    private array $chunks = [];

    /** @var list<array{0: int, 1: int}> من أيِّ مقطع، وكم عيّنةً فيه */
    private array $per = [];

    private int $moof = 0;

    private ?int $base = null;

    /** @var array{0: int, 1: int} */
    private array $each = [0, 0];

    private float $long = 0.0;

    /** @var list<array{0: string, 1: float, 2: int}> ثواني كلِّ إطارٍ في كلِّ وصفٍ وأقصى حجمه، و`opus` تقول حزمتُه طولَها */
    private array $codecs = [];

    private bool $bad = false;

    private function __construct() {}

    public static function of(string $path): ?float
    {
        return self::in((string) @file_get_contents($path));
    }

    /** الملفُّ في الذاكرة */
    public static function in(string $b): ?float
    {
        return self::measure($b)[0] ?? null;
    }

    /** أطولُ ما يمكن أن يُسمع منه: هو طولُه، إلا AAC فبأصغر إطارٍ يتّسع له حجمُه */
    public static function most(string $b): ?float
    {
        $s = self::measure($b);

        return $s === null ? null : max($s);
    }

    /** @return ?array{0: float, 1: float} */
    private static function measure(string $b): ?array
    {
        $s = match (true) {
            str_starts_with($b, "\x1a\x45\xdf\xa3") => self::webm($b),
            str_starts_with($b, 'OggS') => self::ogg($b),
            str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WAVE' => self::wav($b),
            substr($b, 4, 4) === 'ftyp' => self::mp4($b),
            default => null,
        };

        [$long, $most] = is_array($s) ? $s : [$s, $s];

        return $long !== null && is_finite($long) && $long > 0 ? [$long, (float) $most] : null;
    }

    private static function wav(string $b): ?float
    {
        $rate = null;
        for ($at = 12, $n = 0; $at + 8 <= strlen($b) && $n < self::MOST; $n++) {
            $size = self::uint(strrev(substr($b, $at + 4, 4)));
            if (substr($b, $at, 4) === 'fmt ' && $at + 24 <= strlen($b)) {
                /** @var array{tag: int, channels: int, rate: int, bytes: int, block: int, bits: int} $f */
                $f = unpack('vtag/vchannels/Vrate/Vbytes/vblock/vbits', substr($b, $at + 8, 16));
                $tag = $f['tag'] === 0xFFFE ? self::uint(strrev(substr($b, $at + 32, 2))) : $f['tag'];
                // بلا ضغطٍ أو بضغط الهاتف (A-law وµ-law): حجمُ الثانية يُحسب، ولا يُؤخذ من الرقم المكتوب له
                if (! in_array([$tag, $f['bits']], [[1, 8], [1, 16], [1, 24], [1, 32], [3, 32], [3, 64], [6, 8], [7, 8]], true) || $f['channels'] < 1 || $f['channels'] > 8 || $f['rate'] < 4000 || $f['rate'] > 192000) return null;
                $rate = $f['rate'] * $f['channels'] * intdiv($f['bits'], 8);
                if ($f['bytes'] > 0) $rate = min($rate, $f['bytes']);
            }
            // من يكتب وهو يسجّل يترك الحجمَ صفراً أو أقصاه: يُقاس بما وصل
            if (substr($b, $at, 4) === 'data') return $rate ? (strlen($b) - $at - 8) / $rate : null;
            $at += 8 + $size + $size % 2;
        }

        return null;
    }

    private static function ogg(string $b): ?float
    {
        [$sum, $written, $last] = [0.0, 0.0, []];
        $streams = [];   // لكلِّ تيّارٍ: كم حزمةً مرّت، وما بقي من حزمةٍ لم تكتمل
        for ($at = 0, $n = 0; $at < strlen($b); $n++) {
            if ($n >= self::MOST || $at + 27 > strlen($b) || substr($b, $at, 4) !== 'OggS') return null;
            $id = substr($b, $at + 14, 4);
            $parts = ord($b[$at + 26]);
            $body = $at + 27 + $parts;
            if (ord($b[$at + 5]) & 2) {   // تيّارٌ جديد: يُجمع إلى ما قبله
                if (substr($b, $body, 8) !== 'OpusHead') return null;
                $written += ($last[$id] ?? 0) / 48000;
                [$streams[$id], $last[$id]] = [[0, ''], 0];
            }
            if (! isset($streams[$id])) return null;
            $place = substr($b, $at + 6, 8);
            if ($place !== str_repeat("\xff", 8)) $last[$id] = max($last[$id], self::uint(strrev($place)));
            for ($i = 0; $i < $parts; $i++) {
                $size = ord($b[$at + 27 + $i] ?? "\0");
                $streams[$id][1] .= substr($b, $body, $streams[$id][1] === '' ? min(2, $size) : 0);
                if ($streams[$id][1] === '' && $size > 0) return null;
                $body += $size;
                if ($size === 255) continue;
                if ($streams[$id][0]++ >= 2 && $streams[$id][1] !== '') {   // الأوليان وصفٌ لا صوت
                    if (($s = self::opus($streams[$id][1])) === null) return null;
                    $sum += $s;
                }
                $streams[$id][1] = '';
            }
            $at = $body;
        }

        return $sum > 0 ? max($sum, $written + array_sum($last) / 48000) : null;
    }

    /** ثواني حزمةٍ واحدة، من بايتها الأوّل (RFC 6716 §3.1). ولا حزمةَ فوق ١٢٠ جزءاً من الألف */
    private static function opus(string $start): ?float
    {
        if ($start === '') return 0.0;
        $toc = ord($start[0]);
        $kind = $toc >> 3;
        $ms = match (true) {
            $kind < 12 => [10, 20, 40, 60][$kind & 3],
            $kind < 16 => [10, 20][$kind & 1],
            default => [2.5, 5, 10, 20][$kind & 3],
        };
        $frames = [1, 2, 2, isset($start[1]) ? ord($start[1]) & 0x3F : 0][$toc & 3];

        return $frames > 0 && $ms * $frames <= 120 ? $ms * $frames / 1000 : null;
    }

    /** المتصفّحُ يكتب WebM ولا يكتب طولَه في رأسه: يُجمع طولُ حزمه */
    private static function webm(string $b): ?float
    {
        [$scale, $written, $cluster, $last, $sum, $opus, $heard] = [1_000_000, 0.0, 0, 0, 0.0, 0, 0];
        for ($at = 0, $n = 0; $at < strlen($b); $n++) {
            [$id, $at] = self::vint($b, $at, true);
            [$size, $at] = self::vint($b, $at, false);
            if ($id === null || $n >= self::MOST) return null;
            if (in_array($id, [0x18538067, 0x1549A966, 0x1F43B675, 0xA0, 0x1654AE6B, 0xAE], true)) continue;   // يُقرأ ما بداخله
            if ($size === null) return null;
            $v = substr($b, $at, min($size, 8));
            if ($id === 0x2AD7B1) $scale = self::uint($v) ?: $scale;
            if ($id === 0x4489) $written = (float) (strlen($v) === 4 ? unpack('G', $v)[1] : (strlen($v) === 8 ? unpack('E', $v)[1] : 0));
            if ($id === 0xE7) $cluster = self::uint($v);
            if ($id === 0x6D80) return null;   // مضغوطٌ أو مشفَّرٌ فوق ترميزه
            if ($id === 0x86) {
                if ($v !== 'A_OPUS') return null;
                $opus++;
            }
            if ($id === 0xA3 || $id === 0xA1) {
                [, $to] = self::vint($b, $at, false);
                $off = self::uint(substr($b, $to, 2));
                $last = max($last, $cluster + ($off > 32767 ? $off - 65536 : $off));
                // حزمٌ مجموعةٌ في كتلةٍ واحدة: لا يكتبها متصفّح، ولا نعدّها
                if (ord($b[$to + 2] ?? "\0") & 0x06 || $to + 3 > $at + $size) return null;
                if (($s = self::opus(substr($b, $to + 3, min(2, $at + $size - $to - 3)))) === null) return null;
                $sum += $s;
                $heard += $size;
            }
            $at += $size;
        }

        return $opus !== 1 || $sum <= 0 || self::hides(strlen($b), $heard, $n * 12) ? null : max($sum, max($written, $last) * $scale / 1_000_000_000);
    }

    /** أفي الملفِّ أكثرُ مما قيس؟ */
    private static function hides(int $all, int $heard, int $marks = 0): bool
    {
        return $all - $heard - $marks > self::OTHER_BYTES;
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

    /** إطاراتُه بعددها في جدول عيّناته، ما دام الجدولُ يصف الصوتَ كلَّه ويوافق الزمنَ المكتوب @return ?array{0: float, 1: float} الطولُ، وأطولُ ما يمكن */
    private static function mp4(string $b): ?array
    {
        $s = new self;
        $s->boxes($b, 0, strlen($b), 0);
        $sound = array_sum(array_map(static fn (array $d) => $d[1] - $d[0], $s->data));
        $said = array_sum($s->sizes);
        if ($s->bad || $s->n >= self::MOST || count($s->codecs) !== 1 || $s->sizes === [] || $said > $sound || $sound - $said > self::LOOSE_BYTES || ($at = $s->places()) === null) return null;
        [$codec, $frame, $most] = $s->codecs[0];
        $long = 0.0;
        foreach ($s->sizes as $i => $size) {
            if ($at[$i] + $size > strlen($b)) return null;
            // عيّنةٌ أكبرُ من أكبر إطارٍ يسمح به الترميز، أو ينتهي إطارُها قبل أن تنتهي، فيها إطاراتٌ لم تُعدّ
            if ($codec !== 'opus' && ($size > $most || ! self::isOneFrame(substr($b, $at[$i], $size)))) return null;
            if (($one = $codec === 'opus' ? self::opus(substr($b, $at[$i], min(2, $size))) : $frame) === null) return null;
            $long += $one;
        }
        $written = $s->long > 0 ? [$s->long] : [];
        foreach ($s->sum as $track => $units) {
            if (($s->time[$track] ?? 0) <= 0) return null;
            $written[] = $units / $s->time[$track];
        }
        foreach ($written as $w) if (abs($w - $long) > 0.5 + 0.05 * $long) return null;

        return [max($long, ...$written), $codec === 'opus' ? $long : max($long, $said / self::LEAST_FRAME * $frame)];
    }

    /** أين تبدأ كلُّ عيّنةٍ في الملف، كما تقول جداولُه. و`null` إن لم تقل لكلِّ عيّنة @return ?list<int> */
    private function places(): ?array
    {
        [$row, $n] = [0, 0];
        foreach ($this->chunks as $i => $at) {
            while (isset($this->per[$row]) && $this->per[$row][0] <= $i + 1) $n = $this->per[$row++][1];
            $this->runs[] = [$at, $n];
            if (++$this->n >= self::MOST) return null;
        }
        $out = [];
        foreach ($this->runs as [$at, $many]) {
            for ($i = 0; $i < $many; $i++) {
                if (! isset($this->sizes[$k = count($out)])) return null;
                $out[] = $at;
                $at += $this->sizes[$k];
            }
        }

        return count($out) === count($this->sizes) ? $out : null;
    }

    /**
     * أتنتهي العيّنةُ حيث ينتهي إطارُها؟ يُمشى ما لا صوتَ فيه (ISO 14496-3 §4.4.2)، وهو ما يُحشى به الملفّ: إطارٌ صامتٌ أربعةُ بايتات. وما فيه
     * صوتٌ لا يُعرف آخرُه بلا فكِّه، فيُعدّ واحداً ويُحسب حجمُه في `most`.
     */
    private static function isOneFrame(string $f): bool
    {
        $at = 0;
        $end = 8 * strlen($f);
        $take = static function (int $n) use ($f, &$at): int {
            for ($v = 0; $n > 0; $n--, $at++) $v = ($v << 1) | ((ord($f[$at >> 3] ?? "\0") >> (7 - ($at & 7))) & 1);

            return $v;
        };
        // أوصافُ النافذة بلا نطاقاتٍ مرمّزة. و`false` إن كان فيها صوت
        $window = static function () use ($take): bool {
            $take(1);
            $short = $take(2) === 2;
            $take(1);
            if ($take($short ? 4 : 6) !== 0) return false;
            $take($short ? 7 : 1);

            return true;
        };
        $channel = static function (bool $own) use ($take, $window): bool {
            $take(8);

            return (! $own || $window()) && $take(3) === 0;
        };
        while ($at + 3 <= $end) {
            switch ($take(3)) {
                case 0: case 3:
                    $take(4);
                    if (! $channel(true)) return true;
                    break;
                case 1:
                    $take(4);
                    $shared = $take(1) === 1;
                    if ($shared && ! $window()) return true;
                    if ($shared) $take(2);
                    if (! $channel(! $shared) || ! $channel(! $shared)) return true;
                    break;
                case 4:
                    $take(4);
                    $align = $take(1) === 1;
                    if (($n = $take(8)) === 255) $n += $take(8);
                    if ($align) $at = ($at + 7) & ~7;
                    $at += 8 * $n;
                    break;
                case 6:
                    if (($n = $take(4)) === 15) $n += $take(8) - 1;
                    $at += 8 * $n;
                    break;
                case 7:
                    return trim(substr($f, ($at + 7) >> 3), "\0") === '';
                default:
                    return true;
            }
        }

        return true;
    }

    private function boxes(string $b, int $at, int $end, int $deep): void
    {
        while ($at + 8 <= $end && ++$this->n < self::MOST) {
            $size = self::uint(substr($b, $at, 4));
            $head = 8;
            if ($size === 1) [$size, $head] = [self::uint(substr($b, $at + 8, 8)), 16];
            $stop = $size === 0 ? $end : min($end, $at + $size);
            if ($stop < $at + $head) {
                $this->bad = true;

                return;
            }
            $in = $at + $head;
            $v = ord($b[$in] ?? "\0");
            $flags = self::uint(substr($b, $in + 1, 3));
            $track = (int) $this->track;
            switch (substr($b, $at + 4, 4)) {
                case 'moof': $this->moof = $at;   // ثم يُقرأ ما بداخله
                case 'moov': case 'trak': case 'mdia': case 'mvex': case 'traf': case 'minf': case 'stbl':
                    if ($deep < 8) $this->boxes($b, $in, $stop, $deep + 1);
                    break;
                case 'mdat': $this->data[] = [$in, $stop]; break;
                case 'tkhd': $this->track = self::uint(substr($b, $in + ($v ? 20 : 12), 4)); break;
                case 'mvhd': case 'mdhd':
                    $time = self::uint(substr($b, $in + ($v ? 20 : 12), 4));
                    $long = substr($b, $in + ($v ? 24 : 16), $v ? 8 : 4);
                    if (substr($b, $at + 4, 4) === 'mdhd') $this->time[$track] = $time;
                    if ($time > 0 && trim($long, "\xff") !== '') $this->long = max($this->long, self::uint($long) / $time);
                    break;
                case 'stsd': $this->codec(substr($b, $in, $stop - $in)); break;
                case 'stz2': $this->bad = true; break;
                case 'stco': case 'co64':
                    $wide = substr($b, $at + 4, 4) === 'co64' ? 8 : 4;
                    $rows = self::uint(substr($b, $in + 4, 4));
                    if ($rows > self::MOST || $in + 8 + $wide * $rows > $stop) $this->bad = true;
                    else for ($i = 0; $i < $rows; $i++) $this->chunks[] = self::uint(substr($b, $in + 8 + $wide * $i, $wide));
                    break;
                case 'stsc':
                    $rows = self::uint(substr($b, $in + 4, 4));
                    if ($rows > 2000 || $in + 8 + 12 * $rows > $stop) $this->bad = true;
                    else for ($i = 0; $i < $rows; $i++) $this->per[] = [self::uint(substr($b, $in + 8 + 12 * $i, 4)), self::uint(substr($b, $in + 12 + 12 * $i, 4))];
                    break;
                case 'stsz':
                    [$one, $count] = [self::uint(substr($b, $in + 4, 4)), self::uint(substr($b, $in + 8, 4))];
                    if ($count > self::MOST || ($one === 0 && $in + 12 + 4 * $count > $stop)) $this->bad = true;
                    else for ($i = 0; $i < $count; $i++) $this->sizes[] = $one ?: self::uint(substr($b, $in + 12 + 4 * $i, 4));
                    break;
                case 'stts':
                    for ($i = 0, $rows = self::uint(substr($b, $in + 4, 4)); $i < $rows && $in + 16 + 8 * $i <= $stop && ++$this->n < self::MOST; $i++)
                        $this->sum[$track] = ($this->sum[$track] ?? 0) + self::uint(substr($b, $in + 8 + 8 * $i, 4)) * self::uint(substr($b, $in + 12 + 8 * $i, 4));
                    break;
                case 'trex': $this->default[self::uint(substr($b, $in + 4, 4))] = [self::uint(substr($b, $in + 12, 4)), self::uint(substr($b, $in + 16, 4))]; break;
                case 'tfhd':
                    $this->track = self::uint(substr($b, $in + 4, 4));
                    $this->each = $this->default[$this->track] ?? [0, 0];
                    $this->base = $flags & 1 ? self::uint(substr($b, $in + 8, 8)) : $this->moof;
                    $to = $in + 8 + ($flags & 1 ? 8 : 0) + ($flags & 2 ? 4 : 0);
                    if ($flags & 8) [$this->each[0], $to] = [self::uint(substr($b, $to, 4)), $to + 4];
                    if ($flags & 0x10) $this->each[1] = self::uint(substr($b, $to, 4));
                    break;
                case 'trun':
                    $count = self::uint(substr($b, $in + 4, 4));
                    $row = 4 * ((int) (bool) ($flags & 0x100) + (int) (bool) ($flags & 0x200) + (int) (bool) ($flags & 0x400) + (int) (bool) ($flags & 0x800));
                    $first = $in + 8 + ($flags & 1 ? 4 : 0) + ($flags & 4 ? 4 : 0);
                    // أين يبدأ المقطع: يُكتب في كلِّ مقطع، وإلا لم نعرف ما الذي يُسمع
                    if (count($this->sizes) + $count > self::MOST || $first + $count * $row > $stop || ! ($flags & 1) || $this->base === null) {
                        $this->bad = true;
                        break;
                    }
                    $off = self::uint(substr($b, $in + 8, 4));
                    $this->runs[] = [$this->base + ($off > 0x7FFFFFFF ? $off - 0x100000000 : $off), $count];
                    for ($i = 0; $i < $count; $i++) {
                        $this->sum[$track] = ($this->sum[$track] ?? 0) + ($flags & 0x100 ? self::uint(substr($b, $first + $i * $row, 4)) : $this->each[0]);
                        $this->sizes[] = $flags & 0x200 ? self::uint(substr($b, $first + $i * $row + ($flags & 0x100 ? 4 : 0), 4)) : $this->each[1];
                    }
                    break;
            }
            $at = $stop;
        }
    }

    /** ما ترميزُ الصوت، وكم ثانيةً في الإطار */
    private function codec(string $b): void
    {
        $kind = substr($b, 12, 4);
        if (self::uint(substr($b, 4, 4)) !== 1) $this->bad = true;
        elseif ($kind === 'Opus') $this->codecs[] = ['opus', 0.0, 0];
        elseif ($kind === 'mp4a' && ($s = self::aac($b)) !== null) $this->codecs[] = ['aac', ...$s];
        else $this->bad = true;
    }

    /** ثواني إطار AAC من وصفه (ISO 14496-3 §1.6): ١٠٢٤ عيّنةً أو ٩٦٠، بمعدَّل العيّنات الأصليّ. وأقصاه ٧٦٨ بايتاً لكلِّ قناة @return ?array{0: float, 1: int} */
    private static function aac(string $b): ?array
    {
        $at = strpos($b, 'esds');
        if ($at === false) return null;
        $at += 8;
        $open = static function (int $tag) use ($b, &$at): bool {
            if (ord($b[$at] ?? "\0") !== $tag) return false;
            for ($at++; ord($b[$at] ?? "\0") & 0x80; $at++);
            $at++;

            return true;
        };
        if (! $open(3)) return null;
        $flags = ord($b[$at + 2] ?? "\0");
        if ($flags & 0xE0) return null;
        $at += 3;
        if (! $open(4) || ! in_array(ord($b[$at] ?? "\0"), [0x40, 0x67], true)) return null;
        $at += 13;
        if (! $open(5)) return null;
        $bits = '';
        foreach (str_split(substr($b, $at, 12)) as $c) $bits .= sprintf('%08b', ord($c));
        $i = 0;
        $take = static function (int $n) use ($bits, &$i): int {
            $v = (int) bindec(substr($bits, $i, $n));
            $i += $n;

            return $v;
        };
        $rate = static fn (): int => ($x = $take(4)) === 15 ? $take(24) : (self::AAC_RATES[$x] ?? 0);
        $kind = $take(5);
        $hz = $rate();
        $channels = $take(4);
        if ($kind === 5 || $kind === 29) {   // HE-AAC: المعدَّلُ الأوّلُ معدَّلُ الإطار، والثاني ما يُرفع إليه
            $rate();
            $kind = $take(5);
        }

        return $kind === 2 && $hz > 0 && $channels > 0 ? [($take(1) === 1 ? 960 : 1024) / $hz, 768 * ($channels === 7 ? 8 : $channels)] : null;
    }

    /** عددٌ بلا إشارة، أكبرُ خانتيه أوّلاً */
    private static function uint(string $raw): int
    {
        $v = 0;
        foreach ($raw === '' ? [] : str_split(substr($raw, -7)) as $c) $v = ($v << 8) | ord($c);

        return $v;
    }
}
