<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Made;
use ZipArchive;

/**
 * يفتح تقريراً مضغوطاً قطعةً قطعة. ملفٌّ صغيرٌ قد يكون ضخماً، فيقف عند طولٍ وعند كذا مرّةٍ من حجمه قبل أن يُكتب المزيد.
 * ونهايتُه تُقاس بالبصمة التي يحملها: نصفُ تقريرٍ لا شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Unpacked.php
 */
final class Unpacked
{
    private const PIECE = 16_384;

    /** @throws Refused */
    public static function to(string $from, string $to, Made $made): void
    {
        $file = fopen($to, 'wb');

        try {
            match ($made->packed) {
                'gzip' => self::gzip($from, $file, $made),
                'zip' => self::zip($from, $file, $made),
                default => self::plain($from, $file, $made),
            };
        } finally {
            fclose($file);
        }
    }

    /** @param  resource  $to */
    private static function plain(string $from, $to, Made $made): void
    {
        filesize($from) > $made->mostBytes && throw new Refused(Refused::NOT_AN_ANSWER, 'too_large');
        $file = fopen($from, 'rb');
        stream_copy_to_stream($file, $to);
        fclose($file);
    }

    /** @param  resource  $to */
    private static function gzip(string $from, $to, Made $made): void
    {
        $file = fopen($from, 'rb');
        $opening = inflate_init(ZLIB_ENCODING_GZIP);
        [$long, $most] = [0, self::most((int) filesize($from), $made)];

        try {
            while (! feof($file)) {
                // القطعةُ تحمل على الأكثر ألفَ مثلٍ لها، وهو أقلُّ ممّا يُمسك دفعة.
                $piece = (string) fread($file, self::PIECE);
                $more = $piece === '' ? '' : @inflate_add($opening, $piece);
                $more === false && throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');
                $long += strlen($more);
                $long > $most && throw new Refused(Refused::NOT_AN_ANSWER, 'too_large');
                fwrite($to, $more);
            }
        } finally {
            fclose($file);
        }

        inflate_get_status($opening) === ZLIB_STREAM_END || throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');
    }

    /** @param  resource  $to */
    private static function zip(string $from, $to, Made $made): void
    {
        $zip = new ZipArchive;
        $zip->open($from, ZipArchive::RDONLY) === true || throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');

        try {
            // التقريرُ ملفٌّ واحد. وأيُّ واحدٍ من عدّةٍ هو الصحيحُ لا يُخمَّن، واسمُه لا يُستعمل.
            $its = $zip->numFiles === 1 ? $zip->statIndex(0) : false;
            $its === false && throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
            $most = self::most((int) filesize($from), $made);
            $its['size'] > $most && throw new Refused(Refused::NOT_AN_ANSWER, 'too_large');
            $file = $zip->getStreamIndex(0);
            $file === false && throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
            [$long, $sum] = [0, hash_init('crc32b')];

            while (! feof($file) && ($piece = @fread($file, self::PIECE)) !== false && $piece !== '') {
                $long += strlen($piece);
                $long > $most && throw new Refused(Refused::NOT_AN_ANSWER, 'too_large');
                hash_update($sum, $piece);
                fwrite($to, $piece);
            }

            fclose($file);
            $long === $its['size'] && hash_final($sum) === sprintf('%08x', $its['crc'] & 0xFFFFFFFF) || throw new Refused(Refused::NOT_AN_ANSWER, 'cut_off');
        } finally {
            $zip->close();
        }
    }

    private static function most(int $packed, Made $made): int
    {
        return min($made->mostBytes, max(Made::SMALL, $packed * $made->mostTimes));
    }
}
