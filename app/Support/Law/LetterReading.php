<?php

namespace App\Support\Law;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Ai\Sources\DocumentText;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Digits;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Documents/{Correspondence/NoticeReading,Reading/ValueReader}.php
 *
 * **ما يقوله الكتابُ المرفقُ عن نفسه.** يُقترح المُرسلُ والرقمُ والتاريخُ وموعدُ الردّ، كلٌّ بسطره. يُملأ به نموذجُ التعديل، فلا يُكتب
 * شيءٌ حتى يحفظه إنسانٌ من باب السجلّ نفسِه. والقراءةُ هنا على الخادم بلا نموذج.
 * وما كُتب على وجهين لا يُختار منه. والمهلةُ بالأيام لا يُحسب يومُها: لا نعرف من أيِّ يومٍ تُعدّ ولا ما يُستثنى منها.
 */
final class LetterReading
{
    public const FEATURE = 'law.letter_reading';

    private const EXT = ['pdf', 'docx', 'txt', 'md'];

    private const LINES = 600;

    private const QUOTE = 300;

    private const REF = '(?:رقم\s+(?:الكتاب|الخطاب|الاشاره|الاشعار|المرجع|الصادر|القيد)|(?:ال)?رقم|(?:ال)?مرجع(?:نا)?|(?:ال)?اشاره|اشارتنا|our\s+ref(?:erence)?|ref(?:erence)?(?:\s+no)?|letter\s+no|notice\s+no)';

    private const DAY = '(?:(?:ال)?تاريخ(?:\s+(?:الكتاب|الخطاب|الاشعار|الاصدار))?|حرر\s+في|dated?|date\s+of\s+(?:issue|letter|notice))';

    private const ANSWER = '(?:(?<!\p{L})(?:(?:و|ب|ل|ف)?(?:ال|لل)?(?:رد|اجابه|افاده|جواب)(?:كم|ها|ه)?|توافونا|موافاتنا|تزويدنا|تزودونا)(?!\p{L})|\b(?:reply|respond|response|answer)\b)';

    private const UNTIL = '(?:(?<!\p{L})(?:قبل|اقصاه|اقصاها|حتي|موعد|لا\s+يتجاوز|لا\s+يتعدي|نهايه)(?!\p{L})|\b(?:by|before|until|no\s+later\s+than|not\s+later\s+than|due|deadline)\b)';

    private const PERIOD = '/(?:خلال|في\s+مده|within)\s.{0,40}?(?:يوما?|ايام|اسبوع|اسبوعين|شهر|days?|weeks?|month)(?!\p{L})/u';

    /** كلمةٌ تفتتح اسمَ جهةٍ في رأس كتابها */
    private const OFFICE = '/^(?:وزاره|بلديه|(?:ال)?هيئه|(?:ال)?مؤسسه\s+العامه|(?:ال)?اداره|دائره|محكمه|نيابه|غرفه|بنك|ديوان|مصلحه|مديريه|ministry|municipality|department|court|central\s+bank|chamber|.{2,60}\s(?:authority|municipality|ministry))(?!\p{L})/u';

    /** ما يُقرأ من ملفّات هذه المراسلة: على سجلِّها أو على ورقتها في الملفات @return list<Attachment> فارغةٌ لمن لا يعدّلها */
    public static function papers(?User $u, LegalLetter $l): array
    {
        if ($u === null || hub_is_client($u) || ! hub_can($u, LegalLetter::MODULE, 'e') || ! CompanyFeatures::on(EntityScope::FEATURE, (string) $l->company_id) || ! CompanyFeatures::on(self::FEATURE, (string) $l->company_id)) return [];
        $doc = filled($l->document_id) && hub_field_mode($u, LegalLetter::MODULE, 'documentId') !== 'hide' && hub_read(Document::MODULE, $u)?->where('id', $l->document_id)->exists() ? (string) $l->document_id : null;
        $all = DocumentPolicy::known(Attachment::query(), $u, 'attachments')
            ->where(fn ($w) => $w->where(fn ($x) => $x->where('module', LegalLetter::MODULE)->where('record_id', $l->id))->when($doc !== null, fn ($q) => $q->orWhere(fn ($x) => $x->where('module', Document::MODULE)->where('record_id', $doc))))
            ->where(fn ($w) => $w->whereNull('av_status')->orWhere('av_status', '!=', 'infected'))->orderByDesc('created_at')->orderBy('id')->limit(20)->get();
        DocumentPolicy::primeMemo($all->pluck('id'));

        return $all->filter(fn (Attachment $a) => in_array(strtolower(pathinfo((string) $a->original_name, PATHINFO_EXTENSION)), self::EXT, true)
            && DocumentPolicy::mayLeave($a) && DocumentPolicy::allows($u, $a, 'preview'))->values()->all();
    }

    /**
     * @return array{id: string, name: string, why: ?string, fill: array<string, string>, items: list<array{key: string, label: string, value: ?string, why: ?string, quotes: list<string>}>, none: list<string>, partly: bool}|null
     *                                                                                                                                                                                                                    null إن لم يُطلب ملفٌّ، أو ليس له أن يقرأه
     */
    public static function of(?User $u, LegalLetter $l, string $paper): ?array
    {
        $a = $u === null || $paper === '' ? null : collect(self::papers($u, $l))->firstWhere('id', $paper);
        if ($u === null || $a === null) return null;
        $r = DocumentText::extract($a);
        $out = ['id' => (string) $a->id, 'name' => (string) $a->original_name, 'why' => null, 'fill' => [], 'items' => [], 'none' => [], 'partly' => $r['more'] || $r['unread'] !== []];
        if ($r['status'] !== 'ok' || trim($r['text']) === '') {
            return ['why' => match ($r['status']) { 'scanned' => 'الملفُّ صورٌ ممسوحةٌ بلا نصٍّ يُقرأ. اكتب ما فيه بيدك.', 'too_large' => 'الملفُّ أكبرُ ممّا يُقرأ. اكتب ما فيه بيدك.', default => 'تعذّرت قراءةُ نصّ هذا الملفّ. اكتب ما فيه بيدك.' }] + $out;
        }

        $names = collect(hub_mod(LegalLetter::MODULE)['fields'])->pluck('label', 'key');
        foreach (self::read($r['text'], $l->direction === LegalLetter::OUT) as $key => $found) {
            if (hub_field_mode($u, LegalLetter::MODULE, $key) !== '') continue;
            $now = match ($key) { 'authority' => $l->authority, 'refNo' => $l->ref_no, 'letterOn' => $l->letter_on?->toDateString(), default => $l->reply_by?->toDateString() };
            $label = (string) $names[$key];
            if ($found === []) {
                $out['none'][] = $label;
                continue;
            }
            $values = array_values(array_unique(array_filter(array_column($found, 'value'), is_string(...))));
            $unsure = array_values(array_filter(array_column($found, 'why')));
            [$value, $why] = match (true) {
                count($values) > 1 => [null, 'في الكتاب أكثرُ من قيمة. اختر الصحيحةَ واكتبها.'],
                $unsure !== [] => [null, $unsure[0]],
                filled($now) && $now !== $values[0] => [null, 'في السجلِّ «' . $now . '»، وفي الكتاب «' . $values[0] . '». لم نغيّره.'],
                default => [$values[0], filled($now) ? 'كما في السجلّ.' : null],
            };
            if ($value !== null && blank($now)) $out['fill'][$key] = $value;
            $out['items'][] = ['key' => $key, 'label' => $label, 'value' => $value, 'why' => $why, 'quotes' => array_slice(array_values(array_unique(array_column($found, 'quote'))), 0, 4)];
        }

        return $out;
    }

    /**
     * @param  bool  $ours  كتابٌ منّا: الجهةُ من كُتب إليها، لا من في رأسه
     * @return array{authority: list<array{value: ?string, why: ?string, quote: string}>, refNo: list<array{value: ?string, why: ?string, quote: string}>, letterOn: list<array{value: ?string, why: ?string, quote: string}>, replyBy: list<array{value: ?string, why: ?string, quote: string}>}
     */
    public static function read(string $text, bool $ours = false): array
    {
        $lines = array_slice(array_values(array_filter(array_map(fn (string $x) => trim((string) preg_replace('/\s+/u', ' ', $x)), explode("\n", $text)), fn (string $x) => $x !== '')), 0, self::LINES);
        $out = ['authority' => [], 'refNo' => [], 'letterOn' => [], 'replyBy' => []];
        $label = fn (string $words) => '/^(?:' . $words . ')\s*(?:\.\s*)?(?:[:\/#]|-\s|no\.?)\s*/u';
        $who = $label($ours ? 'الي|(?:ال)?مرسل\s+اليه|to|السيد|الساده' : 'من|(?:ال)?مرسل|(?:ال)?جهه(?:\s+المرسله)?|from|sender');
        $head = null;
        foreach ($lines as $i => $line) {
            [$at, $quote] = [self::bare($line), mb_substr($line, 0, self::QUOTE)];
            // العنوانُ في سطرٍ وقيمتُه تحته
            if (isset($lines[$i + 1]) && preg_match('/[:\/]$/u', $line) === 1 && mb_strlen($line) <= 40) [$at, $quote] = [self::bare($line . ' ' . $lines[$i + 1]), mb_substr($line . ' ' . $lines[$i + 1], 0, self::QUOTE)];
            $f = self::fold($at);

            if ($out['authority'] === [] && preg_match($who, $f, $m) === 1 && ($name = self::name(mb_substr($at, mb_strlen($m[0])))) !== null) $out['authority'][] = ['value' => $name, 'why' => null, 'quote' => $quote];
            if (! $ours && $head === null && $i < 8 && mb_strlen($line) <= 90 && preg_match(self::OFFICE, self::fold(self::bare($line))) === 1) $head = ['value' => rtrim($line, ' .،-'), 'why' => null, 'quote' => mb_substr($line, 0, self::QUOTE)];
            // رقمُ الكتاب في رأسه: في أوّله، لا ما يذكره متنُه من أرقام
            if ($i < 25 && preg_match('/^' . self::REF . '\s*(?:\.\s*)?[:#\/]?\s*(?:no\.?\s*)?(?<v>(?:[\p{L}\d]{1,12}\s?[\/\-_.]\s?)*[\p{L}\d]*\d[\p{L}\d\/\-_.]*)/u', $f, $m, PREG_OFFSET_CAPTURE) === 1) {
                $from = mb_strlen(substr($f, 0, $m['v'][1]));
                $ref = rtrim(mb_substr($at, $from, mb_strlen($m['v'][0])), ' .،-/');
                if (ContractDuties::dates($ref) === []) $out['refNo'][] = ['value' => $ref, 'why' => null, 'quote' => $quote];
            }
            if ($i < 25 && preg_match('/^' . self::DAY . '(?!\p{L})/u', $f) === 1) array_push($out['letterOn'], ...self::days($at, $quote));
            if (preg_match('/' . self::ANSWER . '/u', $f) === 1) {
                $days = preg_match('/' . self::UNTIL . '/u', $f) === 1 ? self::days($at, $quote) : [];
                array_push($out['replyBy'], ...$days);
                if ($days === [] && preg_match(self::PERIOD, $f) === 1) $out['replyBy'][] = ['value' => null, 'why' => 'كتبها الكتابُ مهلةً لا يوماً، ولا نحسبها. احسبها واكتب يومَها.', 'quote' => $quote];
            }
        }
        if ($out['authority'] === [] && $head !== null) $out['authority'][] = $head;

        return $out;
    }

    /** @return list<array{value: ?string, why: ?string, quote: string}> */
    private static function days(string $line, string $quote): array
    {
        $out = [];
        foreach (ContractDuties::dates($line) as [$day, $unsure]) {
            [$y, $m, $d] = array_map('intval', explode('-', $day));
            if ($y < 1990 || $y > 2100 || ! checkdate($m, $d, $y)) continue;   // الهجريُّ لا يُحوَّل
            $out[] = $unsure === null ? ['value' => $day, 'why' => null, 'quote' => $quote] : ['value' => null, 'why' => $unsure . '.', 'quote' => $quote];
        }

        return $out;
    }

    /** الاسمُ بلا عنوان بريده، أو null لما ليس اسماً */
    private static function name(string $said): ?string
    {
        $name = trim((string) preg_replace('/\s*<[^>]*>\s*$/u', '', trim($said)), " \"'.،");

        return mb_strlen($name) >= 3 && mb_strlen($name) <= 160 && preg_match('/\p{L}{2}/u', $name) === 1 ? $name : null;
    }

    /** بلا تشكيلٍ ولا تطويل */
    private static function bare(string $s): string
    {
        return (string) preg_replace('/[\p{Mn}\x{0640}\x{200E}\x{200F}]+/u', '', $s);
    }

    /** للمطابقة: حرفٌ بحرف، فموضعُه في الأصل موضعُه هنا */
    private static function fold(string $s): string
    {
        return mb_strtolower(strtr(Digits::latin($s), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']));
    }
}
