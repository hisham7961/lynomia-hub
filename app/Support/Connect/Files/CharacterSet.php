<?php

namespace App\Support\Connect\Files;

/**
 * بأيِّ حروفٍ كُتب الملفّ. العربيّةُ تُحفظ بثلاث طرقٍ ما زالت تُطلب، ولا شيءَ منها في ASCII.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/CharacterSet.php (القراءةُ وحدها)
 */
final class CharacterSet
{
    public const UTF_8 = 'utf_8';

    /** ومعها العلامةُ التي تضعها جداولُ البيانات في أوّل الملفّ */
    public const UTF_8_MARKED = 'utf_8_marked';

    public const ASCII = 'ascii';

    public const WINDOWS_ARABIC = 'windows_1256';

    public const ISO_ARABIC = 'iso_8859_6';

    public const UTF_16_LITTLE = 'utf_16le';

    public const UTF_16_BIG = 'utf_16be';

    public const WINDOWS_WESTERN = 'windows_1252';

    public const ISO_WESTERN = 'iso_8859_1';

    /** ما يُقرأ */
    public const READ = [self::UTF_8, self::UTF_8_MARKED, self::ASCII, self::WINDOWS_ARABIC, self::ISO_ARABIC, self::UTF_16_LITTLE, self::UTF_16_BIG, self::WINDOWS_WESTERN, self::ISO_WESTERN];

    /** اسمُ كلٍّ منها عند من يحوّل */
    private const NAMED = [
        self::ASCII => 'ASCII', self::WINDOWS_ARABIC => 'CP1256', self::ISO_ARABIC => 'ISO-8859-6',
        self::UTF_16_LITTLE => 'UTF-16LE', self::UTF_16_BIG => 'UTF-16BE', self::WINDOWS_WESTERN => 'CP1252', self::ISO_WESTERN => 'ISO-8859-1',
    ];

    private const PIECE = 1024 * 1024;

    private const MARK = "\xEF\xBB\xBF";

    /** ما في الملفّ نصّاً نقرؤه */
    public static function decode(string $bytes, string $set): string
    {
        $read = isset(self::NAMED[$set]) ? @iconv(self::NAMED[$set], 'UTF-8', $bytes) : $bytes;

        return (string) preg_replace('/^' . self::MARK . '/', '', (string) $read);
    }

    /**
     * أيُّها هو من حروف الملفّ نفسِه، أو null حيث ليس نصّاً.
     *
     * حرفٌ في خانةٍ واحدةٍ لا يقول من أيِّ قائمةٍ هو. يُؤخذ هنا على أنّه عربيّةُ Windows لأنّها ما تكتبه بنوكُ المنطقة
     * وجداولُها، ومن يعرف غيرَ ذلك يقوله.
     */
    public static function recognise(string $path): ?string
    {
        $file = @fopen($path, 'rb');
        if ($file === false) return null;

        try {
            $piece = (string) fread($file, self::PIECE);
            $marked = match (true) {
                str_starts_with($piece, self::MARK) => self::UTF_8_MARKED,
                str_starts_with($piece, "\xFF\xFE") => self::UTF_16_LITTLE,
                str_starts_with($piece, "\xFE\xFF") => self::UTF_16_BIG,
                default => null,
            };
            if ($marked === self::UTF_16_LITTLE || $marked === self::UTF_16_BIG) return $marked;
            if (str_contains($piece, "\0")) return self::twoBytesToALetter($piece);

            [$isUtf8, $rest] = [true, ''];
            for (; $piece !== ''; $piece = (string) fread($file, self::PIECE)) {
                if (str_contains($piece, "\0")) return null;
                $whole = $rest . $piece;
                // قد يكتمل الحرفُ في القطعة التالية
                $cut = preg_match('/[\xC2-\xF4][\x80-\xBF]{0,2}$/D', $whole, $open) === 1 && ! mb_check_encoding($open[0], 'UTF-8') ? strlen($open[0]) : 0;
                $rest = $cut === 0 ? '' : substr($whole, -$cut);
                $isUtf8 = $isUtf8 && mb_check_encoding($cut === 0 ? $whole : substr($whole, 0, -$cut), 'UTF-8');
            }

            return $isUtf8 && $rest === '' ? ($marked ?? self::UTF_8) : self::WINDOWS_ARABIC;
        } finally {
            fclose($file);
        }
    }

    /**
     * الملفُّ نفسُه بـUTF-8 وبلا علامة، قطعةً قطعة.
     *
     * @return bool أكلُّ خانةٍ فيه حرفٌ من تلك القائمة؟
     */
    public static function rewrite(string $path, string $into, string $set): bool
    {
        [$from, $to] = [fopen($path, 'rb'), fopen($into, 'wb')];
        [$rest, $isFirst] = ['', true];
        $isWide = in_array($set, [self::UTF_16_LITTLE, self::UTF_16_BIG], true);

        try {
            while (($piece = (string) fread($from, self::PIECE)) !== '') {
                [$piece, $rest] = [$rest . $piece, ''];
                if ($isWide) {
                    $keep = strlen($piece) - strlen($piece) % 2;
                    // نصفُ حرفٍ من زوجين ينتظر نصفَه الآخر
                    $high = ord($piece[$keep - ($set === self::UTF_16_BIG ? 2 : 1)] ?? "\0");
                    $keep -= $high >= 0xD8 && $high <= 0xDB ? 2 : 0;
                    [$piece, $rest] = [substr($piece, 0, $keep), substr($piece, $keep)];
                }
                $read = isset(self::NAMED[$set]) ? @iconv(self::NAMED[$set], 'UTF-8', $piece) : $piece;
                if ($read === false) return false;
                if ($isFirst) $read = (string) preg_replace('/^' . self::MARK . '/', '', $read);
                $isFirst = false;
                fwrite($to, $read);
            }

            return $rest === '';
        } finally {
            fclose($from);
            fclose($to);
        }
    }

    /** بلا علامةٍ يُعرف ملفُّ الخانتين من فراغاته وأرقامه ونهايات أسطره: خانتُها الأخرى لا شيء */
    private static function twoBytesToALetter(string $piece): ?string
    {
        $looked = substr($piece, 0, 4096);
        $nothing = [0, 0];
        for ($at = 0, $length = strlen($looked); $at < $length; $at++) $nothing[$at % 2] += $looked[$at] === "\0" ? 1 : 0;

        return match (true) {
            $nothing[1] > 0 && $nothing[0] === 0 => self::UTF_16_LITTLE,
            $nothing[0] > 0 && $nothing[1] === 0 => self::UTF_16_BIG,
            default => null,
        };
    }
}
