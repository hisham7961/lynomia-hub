<?php

namespace App\Support\Ai\Verify;

use App\Support\Ai\Ask\AskPolicy;
use Brick\Math\BigDecimal;

/**
 * **أرقامُ الجوابِ مقابلَ ما قرأه الخادمُ في هذا الطلب** (C-019).
 *
 * المسنودُ: ما قاسته أداةٌ مسجَّلة، وقيمةُ حقلٍ قُرئ، و`count`، وعددُ صفوفِ قراءةٍ مكتملة، وما يُحسب منها بلا
 * تأويل (تكرارُ قيمةٍ في عمودٍ قليلِ القيم · مجموعُ عمودٍ عدديّ)، وعددُ بنودٍ عدّدها الجوابُ نفسُه.
 *
 * ورقمٌ داخلَ نصٍّ مقروء («المرحلة ٢»، رقمُ عقد) يُسند ذكرَ النصِّ نفسِه، لا عدداً صادف أن ساواه. ورقمُ السؤالِ
 * يُعاد ذكرُه في جملةٍ تجيب عنه (رقمٌ مقروءٌ أو نفي)، ولا يُؤكَّد به: «هل هي ٤١؟» ليس قراءة.
 *
 * والتواريخُ والأوقاتُ وترقيمُ القوائمِ والمراجعُ `[#1]` ليست أرقاماً هنا.
 */
final class AnswerFigures
{
    /** محارفُ بديلةٌ من المنطقةِ الخاصّة: `CITE` لا يحمل معنى، و`KEPT` نصٌّ يُحسب محتوى */
    private const CITE = 0xE000;

    private const KEPT = 0xE800;

    private const SLOTS = 0x7FF;

    private const MONTHS = 'يناير|فبراير|مارس|[أا]بريل|مايو|يونيو|يوليو|[أا]غسطس|سبتمبر|[أا]كتوبر|نوفمبر|ديسمبر|كانون|شباط|[آا]ذار|نيسان|[أا]يار|حزيران|تموز|[آا]ب|[أا]يلول|تشرين'
        . '|محرم|ربيع|جمادى|رجب|شعبان|رمضان|شوال|ذو|ذي'
        . '|(?i:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';

    /** ليست عدّاً: تاريخٌ · وقتٌ · معرّفٌ · «Q3» و«B2B» و«3rd» */
    private const NOT_FIGURES = '/(?<![A-Za-z\p{N}])(?:'
        . '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}'
        . '|\d{4}[-\/]\d{1,2}[-\/]\d{1,2}(?:[T ]\d{1,2}:\d{2}(?::\d{2})?)?|\d{1,2}[-\/]\d{1,2}[-\/]\d{4}|\d{4}-\d{2}(?![-\d])'
        . '|\d{1,2}:\d{2}(?::\d{2})?'
        // «67 ديسمبر» من «12,345.67 ديسمبر»، و«ديسمبر 12» من «ديسمبر 12,345» كسرُ رقمٍ لا يوم
        . '|(?<!\d[.,])\d{1,2} ?(?:من )?(?:' . self::MONTHS . ')(?![\p{L}])(?: (?:ال)?(?:[أا]ول|ثاني|[آا]خر|قعدة|حجة))?(?:[ ،,]{1,2}\d{4}(?!\d))?'
        . '|(?:' . self::MONTHS . ')(?![\p{L}]) \d{1,2}(?!\d|[.,]\d)(?:,? \d{4}(?!\d))?'
        . '|\d{1,2}(?:st|nd|rd|th|D)(?![\p{L}])|(?!KWD|USD|SAR|AED)[A-Za-z]{1,3}\d{1,2}[A-Za-z]?'
        . ')(?![\p{L}\p{N}])/u';

    private const NEGATES = '/(?<![\p{L}])(?:لا|لم|لن|ليس|ليست|ليسوا|غير|بلا|دون|not|no|none)(?![\p{L}])/u';

    /** جملةٌ تقول إنّها عمّا ظهر لا عن الكلّ — فيُقبل فيها عددُ صفوفِ قراءةٍ مقصوصة */
    private const SAYS_PART = '/معروض|يظهر|ظهر|اظهر|مقصوص|جزئي|جزء|من اصل|علي الاقل|اكثر من|عينه|قرات|قرئ|shown|at least|more than/u';

    /** ما يقول إن الرقمَ لم يحصل بعد، وما يقول إنه حصل. نصٌّ مطويٌّ بـ`Text::fold` */
    private const SAYS_EXPECTED = 'توقع|تقدير|مقدر|لم يحصل|تجربه|(?<![a-z])(?:estimat|forecast|project(?:ed|ion)|predict|expect)';

    private const SAYS_DONE = '(?<![\p{L}])[وف]?(?:(?:بع|حقق|بلغ|وصل|حصل|سجل|صرف|انفق|ربح|كسب|دفع)نا|(?:حصل|تحقق|باع|حقق|سجل|بيع)ت?)(?![\p{L}])|(?<![a-z])(?:sold|earned|recorded|spent|made|achieved|reached)(?![a-z])';

    private const EXPECTED = '(?:ال)?[نمتي]?توقع[\p{L}]*';

    /** «كما توقعنا» و«بلغنا المتوقَّع» تقولان إنه حصل */
    private const CAME_TRUE = '/(?<![\p{L}])(?:كما|مثلما|حسبما|(?:مثل|حسب|وفق) ما)(?: (?:كنا|كانت?|هو|هي|قد))? ' . self::EXPECTED
        . '|(?<![\p{L}])[وف]?(?:حققنا|بلغنا|وصلنا|اصبنا|تحققت?)(?: (?:الي|علي|كل))?(?: ما)? ' . self::EXPECTED
        . '|(?<![a-z])as (?:(?:we|was|were|had) )*(?:expected|forecast(?:ed)?|predicted|projected)|(?<![a-z])(?:met|hit|reached|achieved) (?:(?:the|our|its) )?(?:expect|forecast|project)[a-z]*/u';

    /** وبعد الرقم: «أقلُّ من المتوقَّع» و«وهو ما توقعناه» تقارنه بتوقعٍ ولا تسمّيه توقعاً */
    private const COMPARED = '/(?<![\p{L}])(?:(?:(?:اعلي|اقل|اكثر|ادني|افضل|اسوا|اكبر|اصغر|احسن) (?:من|مما)|(?:زاد|زادت|قل|قلت|نقص|نقصت) (?:عن|علي)|فوق|دون|تحت)(?: ما)? ' . self::EXPECTED . '|توقعنا[\p{L}]*)'
        . '|(?<![a-z])(?:than|above|below|over|under|beyond)(?: (?:the|our|we))* (?:expect|forecast|project|predict|estimat)[a-z]*/u';

    private FigureCheck $check;

    /** ما توقّعته أداةٌ، وما قيس وقُرئ: رقمٌ في الأوّل وليس في الثاني متوقَّعٌ لا مقيس */
    private FigureCheck $expected;

    private FigureCheck $known;

    /** @var array<string, true> صفوفُ قراءاتٍ مقصوصة */
    private array $shown = [];

    /** @var array<string, array<string, true>> رقمٌ داخلَ نصٍّ ⇒ ما جاوره */
    private array $near = [];

    /** @var list<string> نصوصٌ مقروءةٌ فيها أرقام — تُذكر كما هي */
    private array $phrases = [];

    /** @var array<string, true> */
    private array $asked = [];

    /** @var array<string, true> «نصف مليون» كما قُرئت */
    private array $spelled = [];

    /**
     * @param  list<array{tool:string, complete:bool, count:?int, rows:list<array<array-key, mixed>>, measured?:list<array<string, mixed>>, note?:?string}>  $readings  `AskContext::readings()`
     */
    public function __construct(array $readings, string $question = '')
    {
        $this->check = new FigureCheck();
        $this->expected = new FigureCheck();
        $this->known = new FigureCheck();
        foreach ($readings as $r) $this->read($r);
        usort($this->phrases, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach (FigureCheck::numbersIn(self::latin($question)) as $n) $this->asked[ltrim((string) FigureCheck::normalise($n), '-')] = true;
    }

    /** أرقامٌ في الجواب لا سندَ لها، كما كُتبت @return list<string> */
    public function unsupported(string $answer): array
    {
        return $this->review($answer)['wrong'];
    }

    /** الجوابُ بلا الجملِ التي فيها رقمٌ لا سندَ له — و`null` إن لم يبقَ ما يُقال */
    public function without(string $answer): ?string
    {
        $kept = $this->review($answer)['kept'];

        return preg_match('/\p{L}/u', (string) preg_replace('/\[#\d+\]/u', '', $kept)) === 1 ? $kept : null;
    }

    /**
     * أرقامٌ متوقَّعةٌ قالها الجوابُ كأنها حصلت. والحكمُ لكلِّ رقمٍ بما قيل عنه: آخرُ كلمةٍ قبله في جملته، فإن لم يسبقه شيءٌ فما بعده،
     * فإن كان بندَ قائمةٍ فسطرُها. ورقمٌ قيس وتُوقّع معاً لا يُسمّى.
     *
     * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/FigureCheck.php (estimatesGivenAsMeasured)
     *
     * @return list<string> كما كُتبت
     */
    public function expectedAsMeasured(string $answer): array
    {
        if ($this->expected->isEmpty()) return [];
        $slots = $out = [];
        $announced = false;
        foreach (preg_split('/\R+/u', $this->mask($answer, $slots)) ?: [] as $line) {
            $listed = preg_match('/^[ \t]*(?:[-*•▪–]|\x{E7FF}.)[ \t]/u', $line) === 1;
            foreach (preg_split('/(?<=[.!?؟؛])\s+/u', $line) ?: [] as $sentence) {
                if (! $listed) $announced = in_array(true, self::said(strtr($sentence, $slots)), true);
                $text = AmountsInWords::inDigits(self::latin($sentence), true);
                $other = array_column($this->expected->unmatchedIn($text), 'start');
                foreach ($this->known->unmatchedIn($text) as $f) {
                    if (in_array($f['start'], $other, true) || ($f['bare'] && abs((float) $f['key']) < 1000 && ! str_contains($f['key'], '.'))) continue;
                    $before = self::said(strtr(substr($text, 0, $f['start']), $slots));
                    if ($before !== [] ? ! end($before) : ! (self::saidAfter(substr($text, $f['end']), $slots) ?? ($listed && $announced))) $out[] = $f['as'];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** ما في النصِّ من كلمات «متوقَّع» و«حصل» بترتيبها @return list<bool> */
    private static function said(string $text): array
    {
        preg_match_all('/(' . self::SAYS_EXPECTED . ')|' . self::SAYS_DONE . '/u', (string) preg_replace(self::CAME_TRUE, ' ', Text::fold($text)), $m);

        return array_map(fn (string $e) => $e !== '', $m[1]);
    }

    /**
     * وما قيل عن رقمٍ بعده، إلى الرقم الذي يليه: «بين 870 و955 متوقَّعة» عن الطرفين، و«910، ونتوقع 955» عن الثاني وحدَه.
     *
     * @param array<string, string> $slots
     */
    private static function saidAfter(string $rest, array $slots): ?bool
    {
        $rest = (string) preg_replace('/^(?:[^\p{L}\d]*(?:(?:د\.ك|دينار|إلى|الى|حتى|و|to|and|[A-Z]{3})[^\p{L}\d]*)*\d[\d.,]*)+/u', '', $rest);
        $parts = preg_split('/\d/', $rest, 2) ?: [''];
        $clauses = preg_split('/[،,؛]|(?<![\p{L}])(?:لكن|بينما|فيما|اما|but|while|and|و(?=' . self::EXPECTED . '))/u', Text::fold(strtr($parts[0], $slots))) ?: [''];
        if (isset($parts[1]) && count($clauses) > 1) array_pop($clauses);

        return self::said((string) preg_replace(self::COMPARED, ' ', implode(' ، ', $clauses)))[0] ?? null;
    }

    // ── ما قُرئ ──

    private function read(array $r): void
    {
        $ahead = false;
        if (isset($r['count'])) $this->check->measured((int) $r['count']);
        foreach ((array) ($r['measured'] ?? []) as $m) {
            $code = is_string($m['currency'] ?? null) ? $m['currency'] : null;
            $this->check->measured((string) ($m['value'] ?? ''), $code);
            $ahead = $ahead || ! empty($m['expected']);
            (empty($m['expected']) ? $this->known : $this->expected)->measured((string) ($m['value'] ?? ''), $code);
        }
        if (is_string($r['note'] ?? null)) $this->text($r['note'], $ahead);

        $rows = $r['rows'];
        foreach ($rows as $row) {
            $code = $row['currency'] ?? null;
            $code = is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : null;
            foreach ($row as $k => $v) {
                if ($k === 'id' || str_ends_with((string) $k, '_id') || is_bool($v) || $v === null || is_array($v)) continue;
                $v = self::latin((string) $v);
                if (preg_match('/^-?\d[\d,]*(?:\.\d+)?$/', $v) !== 1) {
                    $this->text($v, $ahead);
                    continue;
                }
                $this->check->measured($v, $code);
                ($ahead && in_array($k, ['expected', 'low', 'high'], true) ? $this->expected : $this->known)->measured($v, $code);
            }
        }

        if (isset($r['measured'])) return;   // أداةٌ مسجَّلةٌ تقول عددَها بنفسِها
        // البحثُ يقف عند السقفِ ولا يقول أبقي شيء — فبلوغُه ليس عدّاً
        $complete = $r['complete'] && ($r['tool'] === 'hub_list' || count($rows) < AskPolicy::MAX_ROWS_PER_TOOL);
        if (! $complete) {
            $this->shown[(string) count($rows)] = true;

            return;
        }
        if (! isset($r['count'])) $this->check->measured(count($rows));
        $this->tally($rows);
    }

    /** تكرارُ القيمِ في عمودٍ قليلِها («٣ متأخّرة»)، ومجموعُ عمودٍ عدديٍّ بعملةٍ واحدة */
    private function tally(array $rows): void
    {
        if (count($rows) < 2) return;
        $columns = [];
        foreach ($rows as $row) foreach ($row as $k => $v) if ($k !== 'id' && is_scalar($v)) $columns[$k][] = (string) $v;
        $codes = array_unique($columns['currency'] ?? []);

        foreach ($columns as $k => $values) {
            $times = array_count_values($values);
            if (count($times) <= 8 && count($times) < count($values)) foreach ($times as $n) $this->check->measured($n);
            if (str_ends_with((string) $k, '_id') || count($values) < 2 || count($codes) > 1) continue;
            $sum = BigDecimal::zero();
            foreach ($values as $v) {
                if (preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/', $v) !== 1) continue 2;
                $sum = $sum->plus($v);
            }
            $this->check->measured((string) $sum, preg_match('/^[A-Z]{3}$/', (string) reset($codes)) === 1 ? (string) reset($codes) : null);
        }
    }

    /** نصٌّ مقروء: الكبيرُ والعشريُّ وما له وحدةٌ يُسند بقيمتِه، والصغيرُ المجرَّدُ بجوارِه */
    private function text(string $v, bool $ahead = false): void
    {
        $v = AmountsInWords::inDigits(self::latin($v), true);
        foreach (SpelledNumbers::large($v) as $large) $this->spelled[$large] = true;
        if (preg_match('/\d/', $v) !== 1) return;
        if (mb_strlen(trim($v)) >= 3 && (preg_match('/\p{L}/u', $v) === 1 || mb_strlen(trim($v)) >= 5)) $this->phrases[] = trim($v);

        foreach ((new FigureCheck())->unmatchedIn($v) as $f) {
            if ($f['bare'] && abs((float) $f['key']) < 1000 && ! str_contains($f['key'], '.')) {
                foreach (self::neighbours($v, $f['start'], $f['end']) as $w) $this->near[ltrim($f['key'], '-')][$w] = true;
            } else {
                $this->check->measuredIn(mb_scrub($f['said']));
                if (! $ahead) $this->known->measuredIn(mb_scrub($f['said']));
            }
        }
    }

    // ── الجواب ──

    /** @return array{wrong: list<string>, kept: string} */
    private function review(string $answer): array
    {
        $slots = [];
        $text = $this->mask($answer, $slots);
        preg_match_all('/^[ \t]*(?:[-*•▪–]|\x{E7FF}.)[ \t]/mu', $text, $items);
        $listed = count($items[0]);

        $parts = preg_split('/((?<=[.!?؟؛])(?:[ \t]*[\x{E000}-\x{E7FE}])*\s+|\s*\R+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $wrong = [];
        $kept = '';
        $dropped = false;
        for ($i = 0; $i < count($parts); $i += 2) {
            [$part, $gap] = [$parts[$i], $parts[$i + 1] ?? ''];
            if (preg_match('/[\p{L}\p{N}\x{E800}-\x{EFFF}]/u', $part) === 1) {
                $bad = $this->inSentence($part, $listed);
                $dropped = $bad !== [];
                $wrong = [...$wrong, ...$bad];
            }
            // مرجعٌ أو علامةُ بندٍ وحدَهما يتبعان ما قبلهما
            $kept .= $dropped ? (str_contains($gap, "\n") && $kept !== '' && ! str_ends_with($kept, "\n") ? "\n" : '') : $part . $gap;
        }
        $kept = preg_replace(['/\n{3,}/', '/[ \t]+$/mu'], ["\n\n", ''], $kept) ?? $kept;

        return ['wrong' => array_values(array_unique($wrong)), 'kept' => trim(strtr($kept, $slots))];
    }

    /** @return list<string> */
    private function inSentence(string $sentence, int $listed): array
    {
        $text = AmountsInWords::inDigits(self::latin($sentence), true);
        $fold = ' ' . Text::fold($text) . ' ';
        $wrong = $asked = [];
        $bad = $this->check->unmatchedIn($text);

        foreach ($bad as $f) {
            $key = ltrim($f['key'], '-');
            if ($f['bare'] && $listed >= 2 && $key === (string) $listed) continue;
            if ($f['bare'] && isset($this->shown[$key]) && preg_match(self::SAYS_PART, $fold) === 1) continue;
            if (array_intersect_key(array_flip(self::neighbours($text, $f['start'], $f['end'])), $this->near[$key] ?? []) !== []) continue;
            isset($this->asked[$key]) ? $asked[] = $f['as'] : $wrong[] = $f['as'];
        }
        if ($asked !== []) {
            $answered = count(FigureCheck::numbersIn($text)) > count($bad) || preg_match(self::NEGATES, $fold) === 1;
            if (! $answered) array_push($wrong, ...$asked);
        }
        foreach (SpelledNumbers::large($text) as $large) {
            if (isset($this->spelled[$large])) continue;
            if ($this->check->unmatchedIn($large . ' KWD') !== [] || preg_match('/\d/', $large) !== 1) $wrong[] = $large;
        }

        return $wrong;
    }

    /** يُخرج ما ليس رقماً من النصِّ إلى محارفَ بديلةٍ تعود كما كانت @param array<string, string> $slots */
    private function mask(string $answer, array &$slots): string
    {
        $put = function (int $base) use (&$slots): \Closure {
            return function (array $m) use (&$slots, $base): string {
                $n = count($slots);
                if ($n >= self::SLOTS - 1) return $m[0];
                $slots[$c = mb_chr($base + $n)] = $m[0];

                return $c;
            };
        };
        $text = preg_replace('/[\x{E000}-\x{EFFF}]/u', '', $answer) ?? $answer;
        $text = preg_replace_callback('/\[#\d{1,3}\]/u', $put(self::CITE), $text) ?? $text;

        // ترقيمُ القوائم: يبدأ بواحدٍ ويزيد واحداً — فـ«٣٧. مهمة» وحدَها ليست بندَ قائمة
        $next = 1;
        $text = preg_replace_callback('/^([ \t]*)([\d٠-٩۰-۹]{1,2})([.)\-:]|\))(?=[ \t])/mu', function (array $m) use (&$next, &$slots): string {
            $n = (int) self::latin($m[2]);
            if ($n !== 1 && $n !== $next) return $m[0];
            $next = $n + 1;
            if (count($slots) >= self::SLOTS - 1) return $m[0];
            $slots["\u{E7FF}" . mb_chr(self::CITE + ($i = count($slots)))] = $m[2] . $m[3];

            return $m[1] . "\u{E7FF}" . mb_chr(self::CITE + $i);
        }, $text) ?? $text;

        foreach ($this->phrases as $p) {
            $text = preg_replace_callback('/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/ui', $put(self::KEPT), $text) ?? $text;
        }

        // المطابقةُ على صورةٍ لاتينيّةِ الأرقام: `latin` يُبدل محرفاً بمحرف، فمواضعُ المحارفِ واحدة
        $latin = self::latin($text);
        preg_match_all(self::NOT_FIGURES, $latin, $found, PREG_OFFSET_CAPTURE);
        $out = '';
        $done = 0;
        foreach ($found[0] as [$hit, $at]) {
            $from = mb_strlen(substr($latin, 0, $at));
            $len = mb_strlen($hit);
            $out .= mb_substr($text, $done, $from - $done) . $put(self::KEPT)([mb_substr($text, $from, $len)]);
            $done = $from + $len;
        }

        return $out . mb_substr($text, $done);
    }

    /** الكلمةُ قبل الرقمِ وبعده مطويّتين بلا أداةِ تعريف @return list<string> */
    private static function neighbours(string $text, int $start, int $end): array
    {
        $out = [];
        if (preg_match('/(\p{L}[\p{L}\p{M}]*)[^\p{L}\p{N}.\n]{0,3}$/u', mb_scrub(substr($text, 0, $start)), $m) === 1) $out[] = $m[1];
        if (preg_match('/^[^\p{L}\p{N}.\n]{0,3}(\p{L}[\p{L}\p{M}]*)/u', substr($text, $end), $m) === 1) $out[] = $m[1];

        return array_map(fn (string $w) => (string) preg_replace('/^(?:[وفبلك]?ال|[وف])(?=\p{L}{3})/u', '', Text::fold($w)), $out);
    }

    private static function latin(string $s): string
    {
        return strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',']);
    }
}
