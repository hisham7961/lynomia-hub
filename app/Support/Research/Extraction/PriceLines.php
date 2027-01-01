<?php

namespace App\Support\Research\Extraction;

use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;

/**
 * أسعارُ صفحةٍ **بلا نموذجٍ ولا تخمين**: سطورُها حرفاً بما حولها، وبجانبها ما أعلنته بياناً (`StatedPrice`). يقرؤهما إنسانٌ ويكتب
 * السعرَ بنفسه. ولا سعرَ في صفحةٍ جاهزٌ للقبول، مهما بدا واضحاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Extraction/{Extractor,Prices}.php
 */
final class PriceLines
{
    /** كم سطراً قبله وبعده يُعرض معه */
    private const BESIDE = 2;

    private const SHOWN = 300;

    /** علاماتُ العملات. والحرفان وحدَهما كـ«جم» ليسا مالاً */
    private const MONEY = ['KWD' => 'د\.\s?ك|د ك|دك|دينار كويتي|(?i:KWD|KD)', 'SAR' => 'ر\.\s?س|ريال سعودي|(?i:SAR)', 'AED' => 'د\.\s?إ|درهم إماراتي|(?i:AED)', 'QAR' => 'ر\.\s?ق|ريال قطري|(?i:QAR)', 'BHD' => 'د\.\s?ب|دينار بحريني|(?i:BHD)', 'OMR' => 'ر\.\s?ع|ريال عماني|(?i:OMR)',
        'EGP' => 'ج\.\s?م|جنيه مصري|(?i:EGP)', 'JOD' => 'دينار أردني|(?i:JOD)', 'USD' => 'US\$|(?i:USD)|دولار أمريكي', 'EUR' => '€|(?i:EUR)|يورو', 'GBP' => '(?i:GBP)|جنيه إسترليني',
        '' => 'دينارا?|دنانير|ريالا?|ريالات|درهما?|دراهم|جنيها?|جنيهات|دولارا?|دولارات|ليرة|فلسا?|هللة|روبية|SR|LE|\$|£|﷼|\x{20C1}|₹|₺|¥|(?i:CAD|AUD|CHF|JPY|CNY|INR|PKR|TRY|LBP|SYP|IQD|YER|DZD|MAD|TND|LYD|SDG)'];

    /** عملاتٌ يعرفها القارئُ من اسمها ولا نسجّل بها */
    private const OTHERS = ['CAD' => 'دولار كندي', 'AUD' => 'دولار أسترالي', 'CHF' => '', 'JPY' => '', 'CNY' => '', 'INR' => '₹', 'PKR' => '', 'TRY' => '₺', 'LBP' => '', 'SYP' => '', 'IQD' => 'دينار عراقي', 'YER' => '', 'DZD' => '', 'MAD' => '', 'TND' => '', 'LYD' => '', 'SDG' => ''];

    private const PRICE = '(?:ال)?(?:سعر|ثمن)|(?i:price)';

    private const NUMBER = '\d{1,3}(?:[,٬]\d{3})+(?:[.٫]\d{1,6})?|\d{1,12}(?:[.٫]\d{1,6})?';

    public static function text(string $html): string
    {
        return PageBody::of($html)->text();
    }

    /**
     * `prices` ما يُقبل بضغطةٍ من صفحة: لا شيء، أبداً. و`stated` ما أعلنته بياناً، و`unsure` كم سطرَ سعرٍ في النصّ المحفوظ، و`why` ما لم يُقرأ منها.
     *
     * @return array{prices: array{}, stated: list<array{text: string, numbers: list<string>, currencies: list<string>}>, unsure: int, why: array<string, int>}
     */
    public static function in(string $html, string $text): array
    {
        $got = StatedPrice::of($html);

        return ['prices' => [], 'stated' => $got['said'], 'unsure' => count(self::lines($text)), 'why' => $got['why']];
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
     * الأرقامُ في كلامٍ، وكلٌّ منها بما يُقرأ به: «1.200» ألفٌ ومئتان أو واحدٌ وخُمس. للمقارنة بما كتبه إنسان، لا ليُعرض منها سعر.
     *
     * @param  list<string>  $said
     * @return list<list<string>> بلا تكرار
     */
    public static function numbers(array $said): array
    {
        $out = [];
        foreach ($said as $s) {
            preg_match_all('~(?<![\d.,٬٫])(?:' . self::NUMBER . ')(?!\d|[.,٬٫]\d)~u', self::bare($s), $m);
            foreach ($m[0] as $n) {
                $ways = preg_match('/^\d{1,3}[.,]\d{3}$/', $n) ? [str_replace([',', '.'], '', $n), str_replace(',', '.', $n)] : [strtr($n, [',' => '', '٬' => '', '٫' => '.'])];
                $ways = array_values(array_unique(array_map(static fn (string $w) => (string) BigDecimal::of($w)->toScale(6), $ways)));
                if (! self::isAmong($ways, $out)) $out[] = $ways;
            }
        }

        return $out;
    }

    /**
     * أرقامُ سطور الأسعار لتُقارن بما في البيانات: ما جاور عملةً في سطره، وإلا فكلُّ ما في السطر. «عطر 100 مل 18 د.ك» ثمنُه 18.
     *
     * @param  list<string>  $lines
     * @return list<list<string>>
     */
    public static function priced(array $lines): array
    {
        $money = '(?:' . implode('|', self::MONEY) . ')';
        $said = [];
        foreach ($lines as $l) {
            preg_match_all('~(?<![\d.,٬٫])(?:' . self::NUMBER . ')(?=\s?' . $money . '(?!\p{L}))|(?<!\p{L})' . $money . '\s?\K(?:' . self::NUMBER . ')~u', self::bare($l), $m);
            $said = [...$said, ...($m[0] === [] ? [$l] : $m[0])];
        }

        return self::numbers($said);
    }

    /**
     * العملاتُ التي يسمّيها كلامٌ بيقين، وأفيه علامةٌ تُقرأ لأكثر من عملة («$» و«ريال» و«دينار» وحدَها) ولا اسمَ معها.
     *
     * @return array{codes: list<string>, is_vague: bool}
     */
    public static function currencies(string $said): array
    {
        $said = self::bare($said);
        $codes = [];
        $named = array_diff_key(self::MONEY, ['' => 1]);
        foreach (self::OTHERS as $code => $as) $named[$code] = ($as === '' ? '' : $as . '|') . "(?i:{$code})";
        foreach ($named as $code => $as) if (preg_match("~(?<!\\p{L})(?:{$as})(?!\\p{L})|(?:{$as})\\s?\\d~u", $said) === 1) $codes[] = $code;

        return ['codes' => $codes, 'is_vague' => $codes === [] && preg_match('~(?<!\p{L})(?:' . self::MONEY[''] . ')(?!\p{L})~u', $said) === 1];
    }

    /**
     * عملاتُ سطور الأسعار كما تُعرض: في السطر، وإلا فوحدَها في السطر الذي يجاوره. و`is_vague` إن كان منها ما لا يُعرف بيقين، أو لم تُذكر عملةٌ قطّ.
     *
     * @param  array<int, array{line: string, before: list<string>, after: list<string>}>  $lines
     * @return array{codes: list<string>, is_vague: bool}
     */
    public static function currenciesOf(array $lines): array
    {
        $codes = [];
        $isVague = false;
        foreach ($lines as $l) {
            $got = self::currencies($l['line']);
            foreach ([array_slice($l['before'], -1), array_slice($l['after'], 0, 1)] as $by) {
                if ($got['codes'] !== [] || $got['is_vague'] || preg_match('/^\D{1,20}$/u', self::bare($by[0] ?? '')) !== 1) continue;
                $got = self::currencies($by[0]);
            }
            $codes = [...$codes, ...$got['codes']];
            $isVague = $isVague || $got['is_vague'];
        }

        return ['codes' => array_values(array_unique($codes)), 'is_vague' => $isVague || ($lines !== [] && $codes === [])];
    }

    /** أهذا الرقمُ منها، بوجهٍ من وجوهه؟ @param list<string> $ways @param list<list<string>> $numbers */
    public static function isAmong(array $ways, array $numbers): bool
    {
        foreach ($numbers as $one) if (array_intersect($ways, $one) !== []) return true;

        return false;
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
