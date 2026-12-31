<?php

namespace App\Support\Ai\Sources\Pdf;

use Normalizer;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Readers/Pdf/PdfFont.php
 *
 * ما تعنيه رموزُ خطٍّ واحد وكم يشغل كلٌّ منها. الخطُّ المضمَّنُ بحروفِه اللازمةِ وحدَها يرقّمها كما يشاء، وجدولُه يقول أيُّ حرفٍ
 * كلُّ رقم. وبلا جدولٍ لا يعرف أحد، فتُسلَّم علاماتٍ مجهولةً ليُرى أنّها ليست كلاماً.
 */
final class PdfFont
{
    /** جدولٌ يكتب أكثرَ من هذا، ولو أعاد الرمزَ نفسَه، ملفٌّ فاسد، وفكُّه هو الهجومُ كلُّه */
    private const MOST_CODES = 70000;

    /** رمزٌ واحدٌ يُرسم حرفاً أو حروفاً مدمجة. وما زاد على هذا (بالست عشريّ) قنبلة: يُضاعَف كلّما كُتب الرمز */
    private const LONGEST_SAID = 256;

    /** حروفٌ كما تُرسم، موصولةً أو مدمجةً بغيرها، وهي عند القارئ حروفٌ عاديّة */
    private const DRAWN_FORMS = '/[\x{FB00}-\x{FB06}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}]/u';

    /** خطُّ مستنداتِ Hub نفسِها (mPDF) يعطي بعضَ رسومِه أرقاماً من عنده لا معنى لها خارجَه، ومنها الياءُ في آخرِ الكلمة («في» و«على») */
    private const RIYAZ = [0xE800 => 'آ', 0xE801 => 'آ', 0xE802 => 'أ', 0xE803 => 'أ', 0xE804 => 'إ', 0xE805 => 'إ', 0xE806 => 'ا', 0xE807 => 'ا',
        0xE80A => 'ل', 0xE80E => 'ل', 0xE8D4 => 'ل', 0xE912 => 'ی', 0xE913 => 'ى', 0xE915 => 'ي', 0xE916 => 'ئ', 0xE93D => 'ک', 0xE93F => 'گ', 0xE940 => 'ك', 0xE943 => 'گ', 0xFBD7 => 'وُ', 0xFBD8 => 'وُ'];

    /** عرضُ Helvetica من المسافة إلى `~` بالألف. لا يلزم الملفَّ أن يقوله عن خطٍّ عند كلِّ قارئ */
    private const HELVETICA = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /**
     * @param  array<int, string>  $says  رمزٌ ⇒ حروفُه
     * @param  array<int, float>  $widths  رمزٌ ⇒ عرضُه، لحرفٍ ارتفاعُه واحد
     * @param  ?string  $page  صفحةُ ترميزِ ما سكت عنه الجدول، أو `null` إن عُرف أنّه لا شيء
     */
    private function __construct(
        private readonly array $says,
        private readonly array $widths,
        private readonly float $otherwise,
        private readonly bool $twoBytes = false,
        private readonly ?string $page = 'Windows-1252',
    ) {}

    /** خطٌّ لا يقول عنه الملفُّ شيئاً */
    public static function plain(): self
    {
        return new self([], self::known(''), 0.556);
    }

    public static function of(PdfObjects $file, string $font): self
    {
        $map = preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R\b/', $font, $found) === 1 ? $file->stream((int) $found[1]) : null;
        $says = $map === null ? [] : self::map($map);
        if ($says !== [] && str_contains($font, 'XBRiyaz')) $says = self::RIYAZ + $says;

        if (preg_match('/\/Subtype\s*\/Type0\b/', $font) === 1) {
            $below = $file->under($font, 'DescendantFonts') ?? '';
            $letters = str_contains($below, '<<') ? $below : (string) $file->says(PdfObjects::references($below)[0] ?? -1);

            return new self($says, self::ofLetters($file->under($letters, 'W') ?? ''),
                (preg_match('/\/DW\s+([\d.]+)/', $letters, $found) === 1 ? (float) $found[1] : 1000.0) / 1000, true,
                preg_match('/\/Encoding\s*\/Uni\w+-(?:UCS2|UTF16)-H\b/', $font) === 1 ? 'UTF-16BE' : null);
        }

        $page = str_contains($font, '/MacRomanEncoding') ? 'MACINTOSH' : 'Windows-1252';
        $widths = $file->under($font, 'Widths');

        return new self($says, $widths === null ? self::known($font) : self::inARow($widths, $font), $widths === null ? 0.556 : 0.0, false,
            // جدولٌ يُسقط رمزاً يقول إنّه ليس حرفاً، إلا خطّاً على صفحةِ ترميزٍ معروفة
            $says !== [] && preg_match('/(?:WinAnsi|MacRoman|Standard)Encoding\b/', $font) !== 1 ? null : $page);
    }

    public function codes(): int
    {
        return count($this->says) + count($this->widths);
    }

    /** @return list<array{0: string, 1: float, 2: bool}> ما يقوله كلُّ رمزٍ وعرضُه، وأهو المسافةُ التي تُوسَّع حين يُمدّ السطر */
    public function read(string $bytes): array
    {
        $read = [];
        foreach ($bytes === '' ? [] : str_split($bytes, $this->twoBytes ? 2 : 1) as $unit) {
            $code = $this->twoBytes ? (ord($unit[0]) << 8) | ord($unit[1] ?? "\0") : ord($unit);
            $says = $this->says[$code] ?? $this->unknown($unit);
            $width = $this->widths[$code] ?? $this->otherwise;
            // رقمٌ من عندِ الخطِّ ولا عرضَ له حركةٌ لا حرف
            if ($width === 0.0 && preg_match('/^[\x{E000}-\x{F8FF}]$/u', $says) === 1) $says = '';
            $read[] = [$says, $width, ! $this->twoBytes && $code === 32];
        }

        return $read;
    }

    private function unknown(string $unit): string
    {
        return match (true) {
            // لا تعرف كلُّ نسخةٍ صفحةَ ماكنتوش القديمة، وحروفُها العاديّةُ هي نفسُها
            $this->page === 'MACINTOSH' => (function_exists('iconv') ? @iconv($this->page, 'UTF-8', $unit) : false) ?: (string) mb_convert_encoding($unit, 'UTF-8', 'Windows-1252'),
            $this->page !== null => (string) mb_convert_encoding($unit, 'UTF-8', $this->page),
            $this->says !== [] => '',
            default => "\u{FFFD}",
        };
    }

    /**
     * جدولُ الخطّ من رموزِه إلى حروف: `<0041> <0061>` رمزٌ وحروفُه، و`<0041> <0043> <0061>` مدىً من حرف،
     * و`<0041> <0043> [<0061> <0062> …]` مدىً وقائمةُ حروفه.
     *
     * @return array<int, string>
     */
    private static function map(string $map): array
    {
        $says = [];
        $left = self::MOST_CODES;
        preg_match_all('/beginbfchar(.*?)endbfchar/s', $map, $single);
        preg_match_all('/beginbfrange(.*?)endbfrange/s', $map, $runs);

        foreach ($single[1] as $section) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f\s]*)>/', $section, $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $code, $letters]) if ($left-- > 0) $says[(int) hexdec($code)] = self::letters($letters);
            if ($left < 0) return $says;
        }

        foreach ($runs[1] as $section) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(?:\[([^\[\]]*+)\]|<([0-9A-Fa-f\s]*)>)/', $section, $found, PREG_SET_ORDER);
            foreach ($found as $run) {
                [$from, $to] = [(int) hexdec($run[1]), (int) hexdec($run[2])];
                if (! isset($run[4])) {
                    preg_match_all('/<([0-9A-Fa-f\s]*)>/', $run[3] ?? '', $each);
                    foreach ($each[1] as $at => $letters) if ($left-- > 0) $says[$from + $at] = self::letters($letters);
                    continue;
                }
                if (strlen($run[4]) > self::LONGEST_SAID) continue;
                $first = (string) preg_replace('/\s+/', '', $run[4]);
                [$before, $last] = [substr($first, 0, -4), (int) hexdec(substr($first, -4))];
                for ($code = $from; $code <= $to && $left-- > 0; $code++) {
                    $says[$code] = self::letters($before . sprintf('%04X', ($last + $code - $from) & 0xFFFF));
                }
            }
            if ($left < 0) return $says;
        }

        return $says;
    }

    private static function letters(string $hex): string
    {
        if (strlen($hex) > self::LONGEST_SAID) return '';
        $bytes = @hex2bin((string) preg_replace('/\s+/', '', $hex));

        return $bytes === false || $bytes === '' ? '' : self::ordinary((string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'));
    }

    /** حروفٌ كما تُكتب بدلَ الأشكالِ التي رُسمت بها */
    public static function ordinary(string $letters): string
    {
        if (preg_match(self::DRAWN_FORMS, $letters) !== 1) return $letters;
        $plain = Normalizer::normalize($letters, Normalizer::FORM_KC);

        // حركةٌ رُسمت وحدَها تأتي ومعها ما تقف عليه، ولم يكتبه أحد
        return $plain === false ? $letters : (string) preg_replace('/^[ \x{0640}](?=\p{Mn}+$)/u', '', $plain);
    }

    /**
     * عروضُ خطٍّ كثيرِ الحروف: `12 [500 600]` من رمزٍ فصاعداً، و`12 40 500` لمدى
     *
     * @return array<int, float>
     */
    private static function ofLetters(string $list): array
    {
        $widths = [];
        $left = self::MOST_CODES;
        preg_match_all('/(?<!\d)(\d++)\s*(?:\[([^\[\]]*+)\]|\s(\d++)\s+([\d.]++))/', trim($list, "[] \r\n\t") . ']', $found, PREG_SET_ORDER);
        foreach ($found as $run) {
            if (isset($run[4])) {
                for ($code = (int) $run[1]; $code <= (int) $run[3] && $left-- > 0; $code++) $widths[$code] = (float) $run[4] / 1000;
                continue;
            }
            foreach (preg_split('/\s+/', trim($run[2] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $at => $width) $widths[(int) $run[1] + $at] = (float) $width / 1000;
        }

        return $widths;
    }

    /** @return array<int, float> */
    private static function inARow(string $list, string $font): array
    {
        $first = preg_match('/\/FirstChar\s+(\d+)/', $font, $found) === 1 ? (int) $found[1] : 0;
        // خطٌّ يرسمه الملفُّ نفسُه يقول بأيِّ مقياس
        $measure = preg_match('/\/Subtype\s*\/Type3\b/', $font) === 1
            && preg_match('/\/FontMatrix\s*\[\s*([\d.eE+-]+)/', $font, $found) === 1 ? abs((float) $found[1]) : 0.001;
        $widths = [];
        foreach (preg_split('/\s+/', trim($list, "[] \r\n\t"), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $at => $width) $widths[$first + $at] = (float) $width * $measure;

        return $widths;
    }

    /** @return array<int, float> خطٌّ عند كلِّ قارئ، والملفُّ يسمّيه فقط */
    private static function known(string $font): array
    {
        $widths = [];
        foreach (self::HELVETICA as $at => $width) $widths[32 + $at] = str_contains($font, 'Courier') ? 0.6 : $width / 1000;

        return $widths;
    }
}
