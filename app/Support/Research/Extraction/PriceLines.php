<?php

namespace App\Support\Research\Extraction;

use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;

/**
 * أسعارُ صفحةٍ **بلا نموذجٍ ولا تخمين**. ما أعلنته بياناً يُعرض للقبول (`StatedPrice`). وما كتبته كلاماً تُعرض سطورُه حرفاً بما
 * حولها، ويقرؤها إنسانٌ ويكتب السعرَ بنفسه: لا يُقرأ من الكلام رقمٌ ولا اسم.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Extraction/{Extractor,Prices}.php
 */
final class PriceLines
{
    public const CODES = ['KWD', 'USD', 'SAR', 'AED', 'QAR', 'BHD', 'OMR', 'EGP', 'JOD', 'EUR', 'GBP'];

    /** ثلاثُ خاناتٍ بعد الفاصلة */
    public const THREE = ['KWD', 'BHD', 'OMR', 'JOD'];

    /** كم سطراً قبله وبعده يُعرض معه */
    private const BESIDE = 2;

    private const SHOWN = 300;

    /** علاماتُ العملات. والحرفان وحدَهما كـ«جم» ليسا مالاً */
    private const MONEY = ['KWD' => 'د\.\s?ك|د ك|دك|دينار كويتي|(?i:KWD|KD)', 'SAR' => 'ر\.\s?س|ريال سعودي|(?i:SAR)', 'AED' => 'د\.\s?إ|درهم إماراتي|(?i:AED)', 'QAR' => 'ر\.\s?ق|ريال قطري|(?i:QAR)', 'BHD' => 'د\.\s?ب|دينار بحريني|(?i:BHD)', 'OMR' => 'ر\.\s?ع|ريال عماني|(?i:OMR)',
        'EGP' => 'ج\.\s?م|جنيه مصري|(?i:EGP)', 'JOD' => 'دينار أردني|(?i:JOD)', 'USD' => 'US\$|(?i:USD)|دولار أمريكي', 'EUR' => '€|(?i:EUR)|يورو', 'GBP' => '(?i:GBP)|جنيه إسترليني',
        '' => 'دينارا?|دنانير|ريالا?|ريالات|درهما?|دراهم|جنيها?|جنيهات|دولارا?|دولارات|ليرة|فلسا?|هللة|روبية|SR|LE|\$|£|﷼|\x{20C1}|₹|₺|¥|(?i:CAD|AUD|CHF|JPY|CNY|INR|PKR|TRY|LBP|SYP|IQD|YER|DZD|MAD|TND|LYD|SDG)'];

    private const PRICE = '(?:ال)?(?:سعر|ثمن)|(?i:price)';

    private const NUMBER = '\d{1,3}(?:[,٬]\d{3})+(?:[.٫]\d{1,3})?|\d{1,9}(?:[.٫]\d{1,3})?';

    /** كلامٌ بجوار الرقم يجعله غيرَ ثمن الشيء كلِّه. لا يُقرأ به سعر: يُردّ به ما أعلنته البيانات */
    private const PART = '~شهري|سنوي|أسبوعي|اسبوعي|/\s?(?:شهر|سنة|يوم)|(?<!\p{L})(?:في|كل|لكل|لل?) ?(?:الشهر|السنة|شهر|سنة|متر|كيلو|كغم|كجم|لتر|شخص|مستخدم|قطعة|حبة)|قسط|أقساط|اقساط|دفعات|(?:ت|ي)بدأ|ابتداء|\bمن\s*$|\b(?:monthly|yearly|annual\w*|weekly|per|installments?|instalments?|starting at|starts at|subscription)\b|\bfrom\s*(?:\W*\d|[A-Z]{2,3}\b|$)|/\s?(?:mo|month|yr|year|week|day|kg|g|l|ml|m|user|seat|unit|pc|piece)\b~iu';

    public static function text(string $html): string
    {
        return PageBody::of($html)->text();
    }

    /**
     * `prices` ما أعلنته الصفحةُ بياناً، واحدٌ أو لا شيء. و`unsure` كم سطرَ سعرٍ في النصّ المحفوظ يُقرأ بعين. و`why` لماذا لم يُعرض المُعلَن.
     *
     * @return array{prices: list<array{name: string, amount: string, currency: string, passage: string}>, unsure: int, why: array<string, int>}
     */
    public static function in(string $html, string $text): array
    {
        $got = StatedPrice::of($html, PageBody::of($html));

        return ['prices' => $got['price'] === null ? [] : [$got['price']], 'unsure' => count(self::lines($text)), 'why' => $got['why'] === null ? [] : [$got['why'] => 1]];
    }

    /**
     * سطورٌ فيها سعرٌ كما يقوله النصّ، بما حولها. رقمُ السطر مكانُه في النصّ نفسِه، فبه يُعرف ما قُرئ.
     *
     * @return array<int, array{line: string, before: list<string>, after: list<string>}>
     */
    public static function lines(string $text): array
    {
        $all = explode("\n", $text);
        $plain = array_map(self::bare(...), $all);
        $money = '~(?<![\p{L}])(?:' . implode('|', self::MONEY) . '|' . self::PRICE . ')(?![\p{L}])|(?:' . implode('|', array_filter(self::MONEY, static fn (string $c) => $c !== '', ARRAY_FILTER_USE_KEY)) . ')\s?\d~u';
        $out = [];
        foreach ($plain as $i => $l) {
            if (! preg_match('/\d/', $l)) continue;
            // العملةُ أو كلمةُ «السعر» في السطر ولو التصقت بما قبلها، أو وحدَها في السطر الذي يجاوره
            $is = preg_match($money, $l) === 1;
            foreach ([$i - 1, $i + 1] as $j) $is = $is || (preg_match('/^\D{1,20}$/u', $plain[$j] ?? '') === 1 && preg_match($money, $plain[$j]) === 1 && mb_strlen($l) <= 20);
            if ($is) $out[$i] = ['line' => self::cut($all[$i]), 'before' => array_map(self::cut(...), array_slice($all, max(0, $i - self::BESIDE), min($i, self::BESIDE))), 'after' => array_map(self::cut(...), array_slice($all, $i + 1, self::BESIDE))];
        }

        return $out;
    }

    private static function cut(string $l): string
    {
        return hub_fit($l, self::SHOWN);
    }

    /**
     * أيقول نصُّ الصفحة غيرَ ما أعلنته بياناتُها؟ المبلغُ ليس فيه، أو مشطوبٌ فيه، أو بعملةٍ أخرى، أو بجواره رقمٌ آخر أو ما يجعله لمدّةٍ
     * أو قسطاً. ونصٌّ لا رقمَ فيه بسعرٍ لا يخالف شيئاً.
     */
    public static function against(PageBody $body, string $amount, string $currency, string $name): bool
    {
        if (self::isPartOfPrice($name)) return true;
        $plain = array_map(static fn (array $l) => self::bare($l['text']), $body->lines);
        $priced = self::lines($body->text());
        foreach ($plain as $i => $l) if (preg_match('/^[^\p{L}\d]*(?:' . self::NUMBER . ')[^\p{L}\d]*$/u', $l)) $priced[$i] ??= [];
        $at = [];
        foreach (array_keys($priced) as $i) if (self::amounts($plain[$i], $amount)[0]) $at[] = $i;
        if ($at === []) return $priced !== [];
        foreach ($at as $i) {
            // «30 د.ك / كيلو»: ثمنُ ما بعد الشرطة
            if ($body->lines[$i]['old'] || self::amounts($plain[$i], $amount)[1] || preg_match('~/\s*\p{L}~u', $plain[$i]) === 1) return true;
            foreach (range($i - self::BESIDE, $i + self::BESIDE) as $j) {
                if (! isset($plain[$j])) continue;
                // جملةٌ طويلةٌ بجوار السعر وصفٌ للصنف لا للسعر
                if (($j === $i || mb_strlen($plain[$j]) <= 40) && self::isPartOfPrice($plain[$j])) return true;
                if (isset($priced[$j]) && $j !== $i && self::amounts($plain[$j], $amount)[1] && ! $body->lines[$j]['old']) return true;
            }
            foreach (self::MONEY as $code => $as) if ($code !== '' && $code !== $currency && preg_match("~(?<![\p{L}])(?:{$as})(?![\p{L}])~u", $plain[$i])) return true;
        }

        return false;
    }

    public static function isPartOfPrice(string $s): bool
    {
        return preg_match(self::PART, self::bare($s)) === 1;
    }

    /** أفي السطر هذا المبلغ، وأفيه غيرُه؟ «1.200» تُقرأ هنا بوجهيها @return array{0: bool, 1: bool} */
    private static function amounts(string $line, string $amount): array
    {
        preg_match_all('~(?<![\d.,٬٫])(?:' . self::NUMBER . ')(?!\d|[.,٬٫]\d)~u', $line, $m);
        [$has, $other] = [false, count($m[0]) === 0];
        foreach ($m[0] as $n) {
            $ways = [strtr($n, [',' => '', '٬' => '', '٫' => '.'])];
            if (preg_match('/^\d{1,3}[.,]\d{3}$/', $n)) $ways = [str_replace([',', '.'], '', $n), str_replace(',', '.', $n)];
            $is = array_filter($ways, static fn (string $w) => BigDecimal::of($w)->isEqualTo($amount)) !== [];
            $has = $has || $is;
            $other = $other || ! $is;
        }

        return [$has, $other];
    }

    private static function bare(string $s): string
    {
        return (string) preg_replace('/[\p{Mn}ـ]+/u', '', Digits::latin($s));
    }

    /** أيقول هذا النصُّ هذا الكلامَ حرفاً بحرف؟ تُطوى المسافاتُ وحدَها */
    public static function says(string $text, string $passage): bool
    {
        $flat = static fn (string $s) => trim((string) preg_replace(['/[\p{Cf}\p{Co}]+/u', '/\s+/u'], ['', ' '], $s));

        return $flat($passage) !== '' && str_contains($flat($text), $flat($passage));
    }

    /** أفي هذا الكلام هذا الرقم؟ */
    public static function names(string $passage, string $number): bool
    {
        preg_match_all('~(?<![\d.,٬٫])(?:' . self::NUMBER . ')(?!\d|[.,٬٫]\d)~u', Digits::latin($passage), $m);
        foreach ($m[0] as $n) if (BigDecimal::of(strtr($n, [',' => '', '٬' => '', '٫' => '.']))->isEqualTo($number)) return true;

        return false;
    }
}
