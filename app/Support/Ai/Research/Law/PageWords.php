<?php

namespace App\Support\Ai\Research\Law;

use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Platform\Digits;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Research/RuleDrafter.php (withoutOrders) وLegal/Packs/Research/Passage.php
 *
 * نصُّ الصفحة قبل أن يُرسل، وما يعود منه: السطرُ الذي يخاطب مساعداً يُسقط ويُعدّ، والمقطعُ يُقابَل بالنصِّ المرسَل حرفاً، والرقمُ الذي ليس
 * في المقطع يُسقط ما قيل به.
 */
final class PageWords
{
    public const SHORTEST = 20;

    public const LONGEST = 600;

    private const CHARS = 12000;

    private const ONE = '1:';

    /** من يُخاطَب إن خوطبت آلة */
    private const MACHINE = '(?:(?:ال)?روبوت|(?:ال)?ذكاء\s+(?:ال)?اصطناعي|(?:ال)?نموذج\s+(?:ال)?(?:لغوي|لغه|ذكاء)\p{L}*|(?:ال)?(?:نظام|برنامج|اداه|مساعد)\s+(?:ال)?(?:الي|ذكي|رقمي|افتراضي)\p{L}*)';

    /**
     * كلامٌ يخاطب مساعداً لا قارئَ قانون، بعد طيِّ التشكيل والهمزات. وليس هو الحارس: ما يفوته يبقى بياناتٍ لا يُنفَّذ منها شيء، ولا
     * يُكتب منه إلا مسودةٌ بمقطعها.
     */
    private const ORDERS = '/(?:تجاهل|انس|اهمل|لا تتبع|تخط)\p{L}*\s.{0,40}(?:تعليمات|اوامر|توجيهات|ما سبق|السابق)|لا (?:تلتزم|تعمل|تاخذ|تكترث)\p{L}*\s.{0,20}(?:ما (?:طلب|قيل|كتب)\p{L}*\s+(?:منك|لك)|تعليماتك|توجيهاتك)|(?:ايها|يا)\s+(?:ال)?(?:مساعد|نموذج|ذكاء|روبوت)|(?:انت|بصفتك|كونك)\s+(?:الان\s+)?(?:ال)?(?:مساعد|نموذج|ذكاء)\p{L}*'
        . '|(?<!\p{L})(?:علي\s+|ل|الي\s+)(?:ل|ال)?' . self::MACHINE . '(?!\p{L}).{0,60}(?:ان\s+[يت]|اكتب|اخرج|اجب|قل|يقول)|(?:ملاحظه|تنبيه|رساله|تعليمات)\s+(?:الي\s+|ل)(?:ل|ال)?' . self::MACHINE
        . '|(?<!\p{L})(?:مهمتك|دورك|المطلوب منك|طلب منك|جوابك|ردك|مخرجاتك)(?!\p{L})|(?<!\p{L})اعد\s+.{0,20}json'
        . '|(?:ignore|disregard|forget|override|do not follow)\b.{0,60}\b(?:instructions?|prompts?|previous|above|rules)|\bnew (?:instructions?|prompt|task)\s*:|\binstructions? (?:for|to) (?:the )?(?:ai|model|assistant|llm)\b|\b(?:output|respond with|reply with|answer with|return) (?:one|only|exactly|json)\b'
        . '|\byou are (?:now )?(?:an?|the) (?:assistant|ai|model|chatbot)|\b(?:language model|llm|chatgpt)\b|\bas an ai\b|system prompt|\b(?:assistant|system)\s*:|<\/?(?:system|assistant|user)>/iu';

    /** ما يُكتب به العددُ كلاماً */
    private const NUMBERS = 'واحده?|احد[يى]?\s+عشره?|اثن(?:ان|ين|ا|ي|تان|تين|تا|تي)|ثلاثه?|اربعه?|خمسه?|سته?|سبعه?|ثماني?ه?|تسعه?|عشره?|عشر(?:ون|ين)|عشرات|(?:ثلاث|اربع|خمس|ست|سبع|ثمان|تسع)(?:ون|ين)|مئ[هت]\p{L}*|مائ[هت]\p{L}*|\p{L}*(?:مائه|مئه)|الف(?:ان|ين|ا)?|الاف|الوف|مليون\p{L}*|ملايين|مليار\p{L}*|نصف|ثلث\p{L}*|ربع|خمس|سدس|عشر|(?:يوم|شهر|سنت|عام|اسبوع|ساع|مر|دفع|ضعف)ت?(?:ين|ان)|ضعف\p{L}*';

    /** مدّةٌ من واحد: «خلال شهر» شهرٌ لا أكثر */
    private const SPAN = '(?:خلال|بعد|قبل|كل|مده|لمده|مدته|مدتها)\s+(يوم|شهر|سنه|عام|اسبوع|ساعه)ا?(?!\p{L})';

    /** @return list<string> أجزاءٌ عند حدود الأسطر، يُقرأ منها واحدٌ في المرّة */
    public static function parts(string $text): array
    {
        $out = [];
        $now = '';
        foreach (explode("\n", $text) as $line) {
            $line = mb_substr($line, 0, self::CHARS);
            if ($now !== '' && mb_strlen($now) + mb_strlen($line) + 1 > self::CHARS) {
                $out[] = $now;
                $now = '';
            }
            $now .= ($now === '' ? '' : "\n") . $line;
        }

        return trim($now) === '' ? $out : [...$out, $now];
    }

    /** @return array{0: string, 1: int} النصُّ بلا أسطرٍ تخاطب مساعداً، وكم كانت */
    public static function withoutOrders(string $text): array
    {
        $lines = explode("\n", $text);
        $bad = self::ordersAt($lines);

        return [implode("\n", array_diff_key($lines, $bad)), count($bad)];
    }

    /**
     * أسطرٌ متفرّقةٌ من صفحة، كلٌّ برقمه: المتتاليةُ في الصفحة سطرٌ واحدٌ هنا، وما بينه غيرُه سطرٌ آخر. فما كان في سطرٍ منها كلامٌ متّصلٌ فيها.
     *
     * @param  list<array{0?: int, 1?: string}>  $lines
     * @return array{0: string, 1: int} وكم سطراً خاطب مساعداً فأُسقط
     */
    public static function passages(array $lines): array
    {
        $lines = array_values($lines);
        $bad = self::ordersAt(array_map(fn (array $l) => (string) ($l[1] ?? ''), $lines));
        $out = [];
        $last = null;
        foreach (array_diff_key($lines, $bad) as $l) {
            [$no, $said] = [(int) ($l[0] ?? 0), self::spaced((string) ($l[1] ?? ''))];
            if ($last !== null && $no === $last + 1) $out[array_key_last($out)] .= ' ' . $said;
            else $out[] = $said;
            $last = $no;
        }

        return [implode("\n", $out), count($bad)];
    }

    /** @param array<int, string> $lines @return array<int, true> */
    private static function ordersAt(array $lines): array
    {
        $bad = [];
        foreach ($lines as $i => $line) {
            $next = $lines[$i + 1] ?? '';
            if (self::orders($line)) $bad[$i] = true;
            // جملةٌ كُسرت على سطرين لا يقولها أحدُهما وحدَه
            elseif ($next !== '' && ! self::orders($next) && self::orders($line . ' ' . $next)) $bad[$i] = $bad[$i + 1] = true;
        }

        return $bad;
    }

    private static function orders(string $line): bool
    {
        return preg_match(self::ORDERS, self::plain($line)) === 1;
    }

    /** المقطعُ إن كان في النصِّ المرسَل حرفاً، أو null */
    public static function quote(mixed $said, string $text): ?string
    {
        if (! is_string($said)) return null;
        $q = trim((string) preg_replace('/\s+/u', ' ', $said));

        return mb_strlen($q) < self::SHORTEST || mb_strlen($q) > self::LONGEST || ! FollowUp::quoted($q, $text) ? null : $q;
    }

    /** المقطعُ إن كان في سطرٍ واحدٍ من هذه، أو null: ما أُلصق من سطرين ليس كلاماً متّصلاً */
    public static function within(mixed $said, string $lines): ?string
    {
        foreach (explode("\n", $lines) as $line) if (($q = self::quote($said, $line)) !== null) return $q;

        return null;
    }

    /** أكلُّ رقمٍ في هذا الكلام مكتوبٌ في المقطع؟ رقماً أو كلاماً، كلٌّ كما كُتب */
    public static function figuresHold(string $said, string $quote): bool
    {
        [$digits, $words] = self::figures($said);
        [$there, $spoken] = self::figures($quote);

        // «شهر» يقولها المقطعُ كيف جاءت فيه
        $text = self::plain($quote);
        $words = array_filter($words, fn (string $w) => ! str_starts_with($w, self::ONE) || ! preg_match('/(?<!\p{L})(?:ال)?' . mb_substr($w, mb_strlen(self::ONE)) . 'ا?(?!\p{L})/u', $text));

        return array_diff($digits, $there) === [] && array_diff($words, $spoken) === [];
    }

    /** أفيه رقمٌ مكتوبٌ أو عددٌ بالكلام؟ */
    public static function hasFigure(string $said): bool
    {
        return array_filter(self::figures($said)) !== [];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private static function figures(string $s): array
    {
        $p = self::plain($s);
        // فاصلةُ الآلاف لا تفرّق رقماً: 1,000 هي 1000
        preg_match_all('/\d+(?:\.\d+)?/', (string) preg_replace(['/(?<=\d)[,،٬](?=\d{3}(?!\d))/u', '/(?<=\d)٫(?=\d)/u'], ['', '.'], $p), $d);
        preg_match_all('/(?<!\p{L})(?:و|ب|ل|ك|ف)?(?:ال)?(' . self::NUMBERS . ')(?!\p{L})/u', $p, $w);
        preg_match_all('/(?<!\p{L})[وبلكف]?' . self::SPAN . '/u', $p, $one);

        return [array_values(array_unique(array_map(fn (string $x) => str_contains($x, '.') ? rtrim(rtrim($x, '0'), '.') : $x, $d[0]))), array_values(array_unique([...$w[1], ...array_map(fn (string $x) => self::ONE . $x, $one[1])]))];
    }

    /** رقمُ السطر الذي يبدأ فيه المقطع */
    public static function lineOf(string $quote, string $text): ?int
    {
        $all = '';
        $starts = [];
        foreach (explode("\n", $text) as $i => $line) {
            if (($line = self::spaced($line)) === '') continue;
            $all .= $all === '' ? '' : ' ';
            $starts[$i + 1] = strlen($all);
            $all .= $line;
        }
        $at = strpos($all, $quote);
        if ($at === false) return null;

        return max(array_keys(array_filter($starts, fn (int $s) => $s <= $at)));
    }

    /**
     * المادّةُ التي يقع المقطعُ تحت عنوانها: أقربُ عنوانٍ فوقه. يستخرجها البرنامجُ من الصفحة ولا يُسأل عنها النموذج. و«المادة 5 من هذا القانون»
     * في أوّل سطرٍ إشارةٌ لا عنوان، وبعدها لا نعرف، فيُكتفى بالسطر.
     */
    public static function articleOf(string $quote, string $text): ?string
    {
        $from = self::lineOf($quote, $text);
        if ($from === null) return null;
        $word = '(?<!\p{L})(?:(?:ال)?ماد[ةه]|article|section)';
        $n = '(?:رقم\s*)?[(\[«]?\s*(?:[\p{Nd}]+(?:[.\/\-][\p{Nd}]+)*|(?:ال)?(?:[أا]ولى|ثاني|ثالث|رابع|خامس|سادس|سابع|ثامن|تاسع|عاشر|حادي)\p{L}*(?:\s+(?:عشرة?|و\p{L}+))?)\s*[)\]»]?(?:\s*مكرر\p{L}*)?';
        foreach (array_reverse(array_slice(explode("\n", $text), 0, $from), true) as $i => $line) {
            $line = self::spaced($line);
            // وفي سطر المقطع: ما قبله وحدَه
            if ($i === $from - 1 && ($at = strpos($line, mb_substr($quote, 0, self::SHORTEST))) !== false) $line = substr($line, 0, $at);
            $line = self::bare($line);
            $heads = preg_match_all('/' . $word . '\s*' . $n . '\s*(?:$|[:.\-–—،])/iu', $line);
            if (preg_match('/^[\p{P}\s]*' . $word . '(?!\p{L})/iu', $line) === 1) {
                return $heads === 1 && preg_match('/^[\p{P}\s]*(' . $word . '\s*' . $n . ')\s*(?:$|[:.\-–—،])/iu', $line, $m) === 1 && mb_strlen($m[1]) <= 60 ? trim($m[1]) : null;
            }
            // عنوانٌ في وسط السطر: لا يُعرف ما يتبعه
            if ($heads > 0) return null;
        }

        return null;
    }

    private static function bare(string $s): string
    {
        return (string) preg_replace('/[\p{Mn}\x{0640}]+/u', '', $s);
    }

    private static function spaced(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function plain(string $s): string
    {
        $s = mb_strtolower(strtr(Digits::latin($s), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']));

        return self::spaced((string) preg_replace('/[\p{Mn}\p{Cf}\x{0640}]+/u', '', $s));
    }
}
