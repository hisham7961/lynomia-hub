<?php

namespace App\Support\Ai\Sources;

use App\Models\Attachment;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Ai\Sources\Pdf\PdfObjects;
use App\Support\Ai\Sources\Pdf\PdfText;
use Illuminate\Support\Facades\Storage;

/**
 * **قارئُ المستندات** — نصُّ المرفق كما يقرؤه الذكاء (docs/ai-hub/47 §العمود ج).
 *
 *  - **PDF:** قارئُنا `PdfText` (PHP خالصة — تصلح للاستضافة المشتركة) صفحةً صفحة، والسطرُ العربيُّ بترتيبِ قراءته.
 *    وما لم يفتحه (ضغطٌ قديم) تُجرَّب له `smalot/pdfparser` ثمّ `pdftotext` إن وُجدت، ولا يُؤخذ منهما سطرٌ عربيّ:
 *    يعطيانه مقلوباً.
 *  - **DOCX · PPTX · XLSX:** أرشيفُ ZIP تُقرأ منه ملفّاتُ XML المعروفة بالنصّ لا بمحلّلِ XML (فلا كيانات
 *    خارجيّة ولا XXE)، وكلُّ مدخلٍ بحجمه المُعلَن قبل فكّه (فلا قنبلةَ ضغط).
 *  - **نصٌّ خامّ** (txt · md · csv · json): UTF-8 أو UTF-16 بعلامته، أو يُحوَّل من windows-1256 الشائع في الملفّات
 *    العربيّة. وبايتاتٌ ليست نصّاً تُرفض: صفحةُ ترميزٍ عربيّةٌ تحوّل أيَّ بايتاتٍ إلى كلامٍ يبدو سليماً.
 *  - **ممسوحٌ ضوئياً** (PDF بلا نصّ): `scanned` — التعرّفُ الضوئيّ خارج هذه المرحلة، ويُعلَن ذلك.
 *
 * والنصُّ المستخرَج **بيانات لا تعليمات**: يُغلَّف عند إرساله للنموذج بسياج `AskContext` كبقيّة المدخلات.
 */
final class DocumentText
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_CHARS = 200000;

    public const MAX_PAGES = 500;

    /** أقصى حجمٍ مفكوكٍ لمدخلٍ واحدٍ في أرشيف Office */
    public const MAX_ENTRY = 20 * 1024 * 1024;

    public const TEXT_EXT = ['txt', 'md', 'csv', 'json', 'log'];

    /** أقلُّ نصيبٍ لبايتاتِ التحكّمِ يدلّ على ملفٍّ ليس نصّاً: النصُّ لا يحمل منها شيئاً، والعشوائيُّ يحمل العُشر */
    private const CONTROL_SHARE = 0.02;

    /** @return array{status: string, kind: ?string, text: string, pages: ?int, error: ?string, each: list<string>, unread: list<int>, more: bool} */
    public static function extract(Attachment $a): array
    {
        $name = (string) ($a->original_name ?: $a->path);
        $kind = self::kind($name);
        if ($kind === null) return self::out('unsupported', null);
        if (! DocumentPolicy::mayLeave($a)) return self::out('failed', $kind, error: 'PRIVILEGED');   // نصُّه يذهب إلى نموذج
        if ((int) $a->size > self::MAX_BYTES) return self::out('too_large', $kind);

        try {
            $abs = Storage::disk($a->disk ?: 'local')->path((string) $a->path);
        } catch (\Throwable $e) {
            return self::out('failed', $kind, error: 'DISK');
        }

        if (! is_file($abs) || ! is_readable($abs)) return self::out('failed', $kind, error: 'MISSING');
        if (KeptFile::size($abs) > self::MAX_BYTES) return self::out('too_large', $kind);

        // الختمُ يُفتح هنا وحدَه، لما حفظناه وببصمته. ولو فُتح في `read()` لفتح الخادمُ نسخةً مختومةً رفعها غيرُنا مع سؤاله
        try {
            return KeptFile::plainly($abs, fn (string $open): array => self::read($open, $name, elsewhere: true), $a->checksum);
        } catch (\Throwable $e) {
            return self::out('failed', $kind, error: mb_substr(class_basename($e), 0, 60));
        }
    }

    private static function kind(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            $ext === 'pdf' => 'pdf',
            in_array($ext, ['docx', 'xlsx', 'pptx'], true) => $ext,
            in_array($ext, self::TEXT_EXT, true) => 'text',
            default => null,
        };
    }

    /**
     * ملفٌّ من مساره واسمِه: نصُّه، ونصُّ كلِّ صفحةٍ وحدَها إن عُرفت صفحاتُه (`each`)، وأرقامُ صفحاتٍ لم يُقرأ ما فيها (`unread`)، وأفيه أكثرُ ممّا قُرئ (`more`).
     *
     * @param  bool  $elsewhere  ما لم يفتحه قارئُنا يُجرَّب له غيرُه، ولا حدَّ لما قد يأخذه: للأوامر لا لمن ينتظر
     * @return array{status: string, kind: ?string, text: string, pages: ?int, error: ?string, each: list<string>, unread: list<int>, more: bool}
     */
    public static function read(string $abs, string $name, int $mostPages = self::MAX_PAGES, bool $elsewhere = false): array
    {
        $kind = self::kind($name);
        if ($kind === null) return self::out('unsupported', null);
        if (! is_file($abs) || ! is_readable($abs)) return self::out('failed', $kind, error: 'MISSING');
        if (filesize($abs) > self::MAX_BYTES) return self::out('too_large', $kind);

        try {
            return match ($kind) {
                'pdf' => self::pdf($abs, $mostPages, $elsewhere),
                'docx' => self::office($abs, 'docx', ['word/document.xml'], '/<\/w:p>/'),
                'pptx' => self::office($abs, 'pptx', self::entries($abs, '#^ppt/slides/slide\d+\.xml$#'), '/<\/a:p>/'),
                'xlsx' => self::office($abs, 'xlsx', ['xl/sharedStrings.xml'], '/<\/si>/'),
                default => self::plain($abs),
            };
        } catch (\Throwable $e) {
            return self::out('failed', $kind, error: mb_substr(class_basename($e), 0, 60));
        }
    }

    /** نصٌّ مطبَّع: مسافاتٌ موحَّدة، وأسطرٌ فارغةٌ متتالية مطويّة، ومقصوصٌ إلى الحدّ */
    public static function clean(string $s, int $most = self::MAX_CHARS): string
    {
        $s = str_replace(["\r\n", "\r", "\t", "\u{00A0}"], ["\n", "\n", ' ', ' '], $s);
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        $s = (string) preg_replace('/[ ]{2,}/u', ' ', $s);
        $s = (string) preg_replace("/\n[ ]+/u", "\n", $s);
        $s = (string) preg_replace("/\n{3,}/u", "\n\n", $s);

        return mb_substr(trim($s), 0, $most);
    }

    private static function pdf(string $abs, int $mostPages, bool $elsewhere): array
    {
        $r = PdfText::read((string) file_get_contents($abs, false, null, 0, self::MAX_BYTES), $mostPages, self::MAX_CHARS);
        if ($r['status'] === PdfText::OK) {
            $text = implode("\n\n", $r['said']);

            return self::out('ok', 'pdf', self::clean($text), $r['pages'], each: array_map(self::clean(...), $r['said']), unread: $r['unread'], more: $r['more'] || mb_strlen($text) > self::MAX_CHARS);
        }
        if ($r['status'] === PdfText::DAMAGED || ($r['status'] === PdfText::SCANNED && $r['unopened'])) return ($elsewhere ? self::pdfElsewhere($abs) : null) ?? self::out('failed', 'pdf', pages: $r['pages'] ?: null, error: 'UNOPENED');

        return $r['status'] === PdfText::SCANNED ? self::out('scanned', 'pdf', pages: $r['pages']) : self::out('failed', 'pdf', pages: $r['pages'] ?: null, error: strtoupper($r['status']));
    }

    /** ما لم يفتحه قارئُنا، بقارئٍ آخر. والسطرُ العربيُّ منه مقلوبٌ فلا يُؤخذ: «لم يُقرأ» أصدقُ من كلامٍ معكوس */
    private static function pdfElsewhere(string $abs): ?array
    {
        $pages = null;
        $text = '';
        try {
            if (class_exists(\Smalot\PdfParser\Parser::class)) {
                $limit = new \Smalot\PdfParser\Config;
                $limit->setDecodeMemoryLimit(PdfObjects::MOST_INFLATED);
                $limit->setRetainImageContent(false);
                $doc = (new \Smalot\PdfParser\Parser([], $limit))->parseFile($abs);
                $pages = count($doc->getPages());
                $text = self::clean($doc->getText());
            } elseif ($bin = self::pdftotext()) {
                exec(escapeshellarg($bin) . ' -q -enc UTF-8 ' . escapeshellarg($abs) . ' - 2>/dev/null', $lines);
                $text = self::clean(implode("\n", $lines));
            }
        } catch (\Throwable) {
            return null;
        }

        return $text === '' || preg_match('/[\p{Arabic}\p{Hebrew}]/u', $text) === 1 ? null : self::out('ok', 'pdf', $text, $pages, more: mb_strlen($text) >= self::MAX_CHARS);
    }

    /** مسارُ `pdftotext` إن وُجد — ولا تنفيذَ لشيءٍ آخر */
    private static function pdftotext(): ?string
    {
        if (! function_exists('exec')) return null;
        foreach (['/usr/bin/pdftotext', '/usr/local/bin/pdftotext'] as $p) {
            if (is_file($p) && is_executable($p)) return $p;
        }

        return null;
    }

    /** @param list<string> $names */
    private static function office(string $abs, string $kind, array $names, string $breakRe): array
    {
        if (! class_exists(\ZipArchive::class)) return self::out('no_reader', $kind);
        $zip = new \ZipArchive;
        if ($zip->open($abs) !== true) return self::out('failed', $kind, error: 'ZIP');

        $parts = [];
        $total = 0;
        foreach ($names as $name) {
            $st = $zip->statName($name);
            if ($st === false) continue;
            $total += (int) $st['size'];
            if ((int) $st['size'] > self::MAX_ENTRY || $total > self::MAX_ENTRY * 2) {
                $zip->close();

                return self::out('too_large', $kind);
            }
            $xml = $zip->getFromName($name);
            if (! is_string($xml)) continue;
            // نصٌّ لا محلّلُ XML: الفقرةُ سطر، ثم تُنزع الوسوم وتُفكّ الكيانات الخمس المعروفة وحدَها
            $xml = (string) preg_replace($breakRe, "\n", $xml);
            $xml = (string) preg_replace('/<(w:tab|w:br|a:br)\b[^>]*\/>/', ' ', $xml);
            $parts[] = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        $zip->close();

        $text = self::clean(implode("\n\n", $parts));

        return $text === '' ? self::out('empty', $kind) : self::out('ok', $kind, $text, $kind === 'pptx' ? count($names) : null);
    }

    /** @return list<string> مدخلاتُ الأرشيف المطابقة، بترتيبٍ طبيعيّ (slide2 قبل slide10) */
    private static function entries(string $abs, string $re): array
    {
        if (! class_exists(\ZipArchive::class)) return [];
        $zip = new \ZipArchive;
        if ($zip->open($abs) !== true) return [];
        $out = [];
        for ($i = 0; $i < $zip->numFiles && $i < 2000; $i++) {
            $n = (string) $zip->getNameIndex($i);
            if (preg_match($re, $n)) $out[] = $n;
        }
        $zip->close();
        natsort($out);

        return array_values($out);
    }

    private static function plain(string $abs): array
    {
        $s = (string) file_get_contents($abs, false, null, 0, self::MAX_BYTES);
        foreach (["\xEF\xBB\xBF" => 'UTF-8', "\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $mark => $written) {
            if (str_starts_with($s, $mark)) $s = (string) mb_convert_encoding(substr($s, strlen($mark)), 'UTF-8', $written);
        }
        if ($s !== '' && preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $s) / strlen($s) > self::CONTROL_SHARE) return self::out('failed', 'text', error: 'NOT_TEXT');
        if (! mb_check_encoding($s, 'UTF-8')) {
            $conv = function_exists('iconv') ? @iconv('WINDOWS-1256', 'UTF-8//IGNORE', $s) : false;
            $s = is_string($conv) ? $conv : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        $text = self::clean($s);

        return $text === '' ? self::out('empty', 'text') : self::out('ok', 'text', $text, more: mb_strlen($s) > self::MAX_CHARS && mb_strlen($text) >= self::MAX_CHARS);
    }

    /**
     * @param  list<string>  $each
     * @param  list<int>  $unread
     * @return array{status: string, kind: ?string, text: string, pages: ?int, error: ?string, each: list<string>, unread: list<int>, more: bool}
     */
    private static function out(string $status, ?string $kind, string $text = '', ?int $pages = null, ?string $error = null, array $each = [], array $unread = [], bool $more = false): array
    {
        return ['status' => $status, 'kind' => $kind, 'text' => $text, 'pages' => $pages, 'error' => $error, 'each' => $each ?: ($text === '' ? [] : [$text]), 'unread' => $unread, 'more' => $more];
    }
}
