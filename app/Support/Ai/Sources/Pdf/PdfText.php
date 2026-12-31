<?php

namespace App\Support\Ai\Sources\Pdf;

use Throwable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Readers/PdfReader.php
 *
 * نصُّ ملفِّ PDF صفحةً صفحةً بترتيبِ قراءته، والسطرُ العربيُّ كما يُقرأ. وما لا يُقرأ يُسمّى سببُه ولا يُعطى فارغاً كأنّه ملفٌّ فارغ:
 * صفحاتٌ هي صور، أو ملفٌّ بكلمةِ مرور، أو خطٌّ لا يقول ما تعنيه رموزُه فتخرج حروفٌ ليست كلاماً، أو ملفٌّ لا يُفكّ.
 *
 * يُقرأ ما تكتبه الصفحةُ وحدَه: لا فعلَ يُشغَّل، ولا رابطَ يُتبَع، ولا ملفَّ مضمَّناً يُفتح، ولا صورةَ تُفكّ.
 */
final class PdfText
{
    public const OK = 'ok';

    public const SCANNED = 'scanned';

    public const ENCRYPTED = 'encrypted';

    public const NO_MAP = 'no_map';

    public const DAMAGED = 'damaged';

    /** أقلُّ من هذا لكلِّ صفحةٍ في ملفٍّ فيه صور: ختمٌ أو ترقيم، لا نصُّها */
    private const LEAST_ON_A_PAGE = 8;

    /** وأقلُّ من هذا في صفحةٍ، والملفُّ فيه صورةٌ بحجم صفحة: قد تكون الصفحةُ هي الصورة */
    private const BARE = 80;

    /** بكسلاتُ ضلعِ الصفحةِ الممسوحة، وشعارٌ قلّما بلغها في الجهتين */
    private const PAGE_DOTS = 800;

    /** نصيبُ ما يُقرأ من حروفِ نصٍّ حقيقيّ */
    private const READABLE_SHARE = 0.85;

    /**
     * @return array{status: string, pages: int, said: list<string>, unread: list<int>, more: bool, unopened: bool}
     *   `said` نصُّ كلِّ صفحة، أو نصُّ الملفِّ كلِّه واحداً حين لا تُعرف صفحاتُه · `unread` أرقامُ صفحاتٍ لم يُقرأ ما فيها ·
     *   `more` في الملفِّ أكثرُ ممّا قُرئ · `unopened` فيه ما لم يُفتح
     */
    public static function read(string $raw, int $mostPages, int $mostChars): array
    {
        $out = ['status' => self::DAMAGED, 'pages' => 0, 'said' => [], 'unread' => [], 'more' => false, 'unopened' => false];
        if (! str_starts_with(ltrim(substr($raw, 0, 1024)), '%PDF-')) return $out;
        if (preg_match('/\/Encrypt\s+\d+\s+\d+\s+R/', $raw) === 1) return ['status' => self::ENCRYPTED] + $out;

        try {
            $file = new PdfObjects($raw);
            $tree = $file->pages($mostPages);
            $pictures = self::pictures($file);
            [$said, $unopened, $short] = self::words($file, $tree['pages'] ?? null, $mostChars, $pictures);
        } catch (Throwable) {
            return $out;
        }

        $text = trim(implode("\n", $said));
        $out = ['pages' => $tree === null ? max(1, min($mostPages, (int) preg_match_all('/\/Type\s*\/Page[^s]/', $raw))) : count($tree['pages']),
            'said' => $tree === null ? [implode("\n\n", $said)] : $said, 'more' => $short || ($tree['more'] ?? false), 'unopened' => $unopened !== []] + $out;
        // من وقف قبل أن يبلغ كلاماً لا يقول إن الملفَّ صورٌ بلا نصّ
        if ($text === '' || ($pictures !== [] && mb_strlen($text) < self::LEAST_ON_A_PAGE * $out['pages'])) return ['status' => $short ? self::DAMAGED : self::SCANNED, 'said' => []] + $out;
        if (! self::readsAsWords($text)) return ['status' => self::NO_MAP, 'said' => []] + $out;

        $bare = in_array(true, $pictures, true) ? array_keys(array_filter($said, fn (string $page) => mb_strlen($page) < self::BARE)) : [];
        $unread = $tree === null ? [] : array_values(array_unique([...$bare, ...$unopened]));
        sort($unread);

        return ['status' => self::OK, 'unread' => array_map(fn (int $at) => $at + 1, $unread)] + $out;
    }

    /**
     * ما في كلِّ صفحةٍ من شجرةِ الصفحات. وبلا شجرةٍ يُقرأ كلُّ مجرىً يكتب بترتيبِه في الملفّ، ولا يُدّعى له رقمُ صفحة.
     *
     * @param  list<array{contents: list<int>, resources: string}>|null  $pages
     * @param  array<int, bool>  $pictures
     * @return array{0: list<string>, 1: list<int>, 2: bool} الصفحات، ومواضعُ ما لم يُفتح كلُّه، وأفي الملفِّ أكثرُ ممّا قُرئ
     */
    private static function words(PdfObjects $file, ?array $pages, int $mostChars, array $pictures): array
    {
        $saysItsFonts = $pages !== null && array_filter($pages, fn (array $page) => $file->under($page['resources'], 'Font') === null) === [];
        $words = new PageWords($file, $saysItsFonts ? [] : self::fontsByName($file));
        $said = $unopened = [];
        $length = 0;
        $short = false;

        foreach ($pages ?? $file->withAStream() as $page) {
            if (is_int($page)) $page = ['contents' => [$page], 'resources' => ''];
            $given = [];
            $size = 0;
            foreach ($page['contents'] as $one) {
                if (isset($pictures[$one])) continue;
                $given[] = $opened = $size > PdfObjects::MOST_INFLATED ? null : $file->stream($one);
                $size += strlen((string) $opened);
            }
            $contents = array_filter($given, 'is_string');
            if ($pages === null && ! str_contains(implode('', $contents), 'BT')) {
                $short = $short || (count($contents) < count($given) && self::mayBeAPage((string) $file->says($page['contents'][0])));
                continue;
            }
            $said[] = $text = implode("\n", $words->on(implode("\n", $contents), $page['resources']));
            $length += mb_strlen($text);
            if (count($contents) < count($given) || $words->missedSomething()) $unopened[] = count($said) - 1;
            if ($length > $mostChars) {
                $short = $short || $pages === null || count($said) < count($pages);
                break;
            }
        }

        return [$said, $unopened, $short || $words->stoppedShort()];
    }

    /** مجرىً يقول ما هو (خطٌّ أو جدولُ كائنات) ليس صفحة */
    private static function mayBeAPage(string $says): bool
    {
        return preg_match('/\/(Type|Subtype|Length1|FunctionType|N)\b/', $says) !== 1 || preg_match('/\/Subtype\s*\/Form\b/', $says) === 1;
    }

    /**
     * خطوطُ الملفِّ بالأسماءِ التي تستعملها صفحاتُه، لصفحةٍ لا تقول أيَّها تعني. وحين يعني الاسمُ أكثرَ من خطٍّ
     * تخرج حروفٌ ليست كلاماً فتُرفض ولا تُنقل.
     *
     * @return array<string, string>
     */
    private static function fontsByName(PdfObjects $file): array
    {
        $fonts = [];
        $are = array_filter($file->all(), fn (string $says) => preg_match('/\/Type\s*\/Font\b/', $says) === 1);
        foreach ($are === [] ? [] : $file->all() as $says) {
            foreach (PdfObjects::named($says) as $name => $number) if (is_int($number) && isset($are[$number])) $fonts[$name] ??= $are[$number];
        }

        return $fonts;
    }

    /** @return array<int, bool> أرقامُ ما في الملفِّ من صور، وأكلٌّ منها بحجم صفحة */
    private static function pictures(PdfObjects $file): array
    {
        $pictures = [];
        foreach ($file->withAStream() as $one) {
            $says = (string) $file->says($one);
            if (preg_match('/\/Subtype\s*\/Image\b/', $says) === 1) $pictures[$one] = self::isAsLargeAsAPage($says);
        }

        return $pictures;
    }

    private static function isAsLargeAsAPage(string $picture): bool
    {
        return preg_match('/\/Width\s+(\d+)/', $picture, $width) === 1 && (int) $width[1] >= self::PAGE_DOTS
            && preg_match('/\/Height\s+(\d+)/', $picture, $height) === 1 && (int) $height[1] >= self::PAGE_DOTS;
    }

    /** أهو كلامٌ أم رموزُ خطٍّ بلا جدول؟ للكلامِ مسافةٌ كلَّ بضعةِ أحرف، ولجدولِ الأرقامِ سطرٌ كلَّ بضعةِ أرقام */
    private static function readsAsWords(string $text): bool
    {
        $length = mb_strlen($text);
        $noise = (int) preg_match_all('/[\x{E000}-\x{F8FF}\x{FFF0}-\x{FFFF}\x{0000}-\x{0008}\x{000B}\x{000E}-\x{001F}]/u', $text);

        return ($length - $noise) / $length >= self::READABLE_SHARE && ($length < 40 || preg_match_all('/\s/u', $text) >= $length / 40);
    }
}
