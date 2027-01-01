<?php

namespace App\Support\Research\Extraction;

use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;

/**
 * أسعارُ صفحةٍ كما تقولها لزائرها، **بلا نموذج**: كلُّ سعرٍ مع سطره من الصفحة. **وما لم يُعرف صنفُه أو عملتُه أو مبلغُه بيقين لا يُعرض**،
 * ويُقال كم سطراً تُرك ولماذا (`WHY`): سعرٌ ناقصٌ يُكتب بيد، وسعرٌ خطأٌ يُبنى عليه قرار.
 *
 * والصنفُ من السطر نفسِه، أو من أصغر صندوقٍ في الصفحة فيه السعرُ وكلامٌ آخر، ما دام فيه سعرٌ واحدٌ واسمٌ واحد. وما تقوله بياناتُها
 * المخفيّة (JSON-LD) يعطي الاسمَ والعملةَ لسعرٍ يراه الزائر، ولا يُصدَّق وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Extraction/{Extractor,Prices}.php
 */
final class PriceLines
{
    private const MOST = 60;

    private const PASSAGE = 600;

    /** لماذا تُرك السعر؟ */
    public const WHY = [
        'old' => 'سعرٌ مشطوبٌ أو سابق',
        'two' => 'أكثرُ من سعرٍ لشيءٍ واحد',
        'range' => 'من سعرٍ إلى سعر، أو «يبدأ من»',
        'amount' => 'رقمٌ يُقرأ بأكثر من وجه',
        'currency' => 'عملةٌ لم تُعيَّن، كـ«دينار» أو «دولار» وحدَها',
        'name' => 'لا يُعرف لأيِّ صنفٍ هو',
        'other' => 'توصيلٌ أو خصمٌ أو قسط، لا سعرُ صنف',
        'more' => 'أكثرُ مما نعرضه من صفحةٍ واحدة',
    ];

    /** ما يعيّن العملةَ بيقين. وبلا نقطةٍ «جم» غراماتٌ لا جنيهات */
    private const SURE = ['KWD' => 'د\.\s?ك\.?|د ك|دك|دينار كويتي|(?i:KWD|KD)', 'SAR' => 'ر\.\s?س\.?|ريال سعودي|(?i:SAR)', 'AED' => 'د\.\s?إ\.?|درهم إماراتي|(?i:AED)', 'QAR' => 'ر\.\s?ق\.?|ريال قطري|(?i:QAR)', 'BHD' => 'د\.\s?ب\.?|دينار بحريني|(?i:BHD)', 'OMR' => 'ر\.\s?ع\.?|ريال عماني|(?i:OMR)',
        'EGP' => 'ج\.\s?م\.?|جنيه مصري|(?i:EGP)', 'JOD' => 'دينار أردني|(?i:JOD)', 'USD' => 'US\$|(?i:USD)|دولار أمريكي', 'EUR' => '€|(?i:EUR)|يورو', 'GBP' => '(?i:GBP)|جنيه إسترليني'];

    /** عملاتُ بلادٍ كثيرة، أو عملةٌ لا يحفظها سجلُّ المنافسين */
    private const UNSURE = 'دينار|دنانير|ريال|ريالات|درهم|دراهم|جنيه|جنيهات|دولار|دولارات|ليرة|فلس|هللة|روبية|درهما|ريالا|دينارا|SR|LE|[A-Z]{0,3}\$|£|﷼|\x{20C1}|₹|₺|¥|(?i:CAD|AUD|NZD|SGD|HKD|CHF|JPY|CNY|INR|PKR|TRY|LBP|SYP|IQD|YER|DZD|MAD|TND|LYD|SDG)';

    /** ثلاثُ خاناتٍ بعد الفاصلة */
    private const THREE = ['KWD', 'BHD', 'OMR', 'JOD'];

    private const NUMBER = '\d{1,3}(?:[,٬]\d{3})+(?:[.٫]\d{1,3})?|\d{1,9}(?:[.٫]\d{1,3})?';

    private const OLD = '~\b(?:بدلا? من|بدل|كان|كانت|سابقا|السابق|القديم|قبل|السعر الأصلي|السعر الاصلي|was|were|old price|regular price|list price|original price|rrp|msrp|before|instead of|compare at)\b~iu';

    private const OTHER = '~\b(?:ال)?(?:خصم|خصومات|تخفيض|توصيل|شحن|قسط|أقساط|اقساط|دفعات|تابي|تمارا|قسيمة|كوبون|عربون|رسوم|غرامة|مقاس|الحد الأدنى|رصيد|استرداد)\b|\b(?:وف?ّ?ر|توفير|للطلبات|طلبات|الطلب|عند الشراء|اشتر|save|off|discount|cashback|delivery|shipping|orders? (?:over|above)|minimum|installments?|instalments?|tabby|tamara|voucher|coupon|deposit|fees?|buy|size)\b|^(?:ال)?ضريبة|^vat\b|%~iu';

    /** كلامٌ حول السعر ليس اسماً لشيء */
    private const LABELS = 'السعر|سعر|الثمن|الآن|الان|حاليا|الحالي|اليوم|فقط|بعد الخصم|العرض|عرض|عرض خاص|خاص|شامل|شاملة|غير|الضريبة|ضريبة القيمة المضافة|القيمة المضافة|بـ|ب|في|من|لكل|كل|لل?قطعة|لل?حبة|شهريا|سنويا|شهري|سنوي|الشهر|السنة|شهر|سنة|يوميا|جديد|حصري|الأكثر مبيعا|الأكثر طلبا|مميز|متوفر|غير متوفر|نفد|نفدت الكمية|نفد من المخزون|أضف إلى السلة|أضف للسلة|اضف الى السلة|اضف للسلة|إضافة إلى السلة|اشتر الآن|اشتري الآن|اطلب الآن|اطلب|اشترك الآن|اشترك|احجز|ابدأ الآن|اختر|المزيد|التفاصيل|عرض التفاصيل|تفاصيل|السلة|المفضلة|'
        . 'price|now|only|today|sale price|sale|new|hot|featured|best seller|in stock|sold out|out of stock|incl|excl|including|excluding|vat|tax|per|each|a|an|the|for|at|month|year|monthly|yearly|annually|mo|yr|add to cart|add to bag|order now|order|subscribe|get started|choose|select|details|more|view|quick view|wishlist';

    /** حجمٌ أو لونٌ من صنفٍ لم يُسمَّ في سطره */
    private const VARIANTS = 'حجم|الحجم|مقاس|لون|كبير|كبيرة|صغير|صغيرة|وسط|متوسط|متوسطة|عائلي|عادي|مل|لتر|غرام|جرام|جم|كغم|كيلو|كجم|سم|قطعة|قطع|حبة|حبات|small|medium|large|regular|xl|xxl|ml|l|g|gm|kg|cm|pcs|pieces?';

    /** نصُّ الصفحة الذي تُؤخذ منه السطورُ حرفاً بحرف، ويُحفظ */
    public static function text(string $html): string
    {
        return PageBody::of($html)->text();
    }

    /** @return array{prices: list<array{name: string, amount: string, currency: string, passage: string}>, unsure: int, why: array<string, int>} */
    public static function in(string $html, string $text): array
    {
        $body = preg_match('~<(?!/?script\b)[a-z]~i', (string) preg_replace('~<script\b.*?</script>~is', '', $html)) === 1 ? PageBody::of($html) : PageBody::plain($text);
        $lines = $body->lines;
        $read = $holds = [];
        foreach ($lines as $i => $l) {
            $read[$i] = self::line($l['text'], $l['old']);
            foreach ($l['in'] as $box) $holds[$box][] = $i;
        }
        $why = [];
        $found = [];
        $lost = static function (string $k) use (&$why): void { $why[$k] = ($why[$k] ?? 0) + 1; };
        $said = self::declared($html);
        foreach ($read as $i => $r) {
            if ($r === null) continue;
            if (isset($r['no'])) { $lost($r['no']); continue; }
            [$bad, $above] = self::around($lines, $read, $holds, $i);
            if ($bad !== null && $bad !== 'name') { $lost($bad); continue; }
            $name = $r['name'] ?? ($bad === null ? $above : null);
            // ما تعلنه الصفحةُ في بياناتها لهذا المبلغ، إن كان واحداً لمبلغٍ يظهر مرّةً واحدة
            $same = array_filter($said, static fn ($d) => BigDecimal::of($d['amount'])->isEqualTo($r['amount']) && in_array($d['currency'], $r['may'], true));
            $names = array_unique(array_map(static fn ($d) => hub_ar_norm($d['name']) . '|' . $d['currency'], $same));
            $once = count(array_filter($read, static fn ($o) => $o !== null && ! isset($o['no']) && BigDecimal::of($o['amount'])->isEqualTo($r['amount']))) === 1;
            if (count($names) === 1 && $once && ($name === null || self::alike($name, array_values($same)[0]['name']))) {
                [$name, $r['currency']] = [array_values($same)[0]['name'], array_values($same)[0]['currency']];
            }
            if ($r['currency'] === null) { $lost('currency'); continue; }
            if ($name === null) { $lost('name'); continue; }
            $found[] = ['name' => $name, 'amount' => $r['amount'], 'currency' => $r['currency'], 'passage' => $lines[$i]['text']];
        }
        // الصنفُ نفسُه بسعرين للمدّة نفسِها: أيُّهما اليوم؟
        $of = [];
        foreach ($found as $f) $of[hub_ar_norm($f['name']) . '|' . self::period($f['passage'])][$f['amount'] . $f['currency']][] = $f;
        $prices = [];
        foreach ($of as $ways) {
            if (count($ways) === 1) $prices[] = array_values($ways)[0][0];
            else foreach ($ways as $w) foreach ($w as $_) $lost('two');
        }
        foreach (array_slice($prices, self::MOST) as $_) $lost('more');

        return ['prices' => array_slice($prices, 0, self::MOST), 'unsure' => array_sum($why), 'why' => $why];
    }

    /**
     * ما في سطرٍ واحد: لا سعر، أو سعرٌ متروكٌ بسببه (`no`)، أو مبلغٌ بعملته واسمُه إن كان فيه.
     *
     * @return array{no: string}|array{amount: string, currency: ?string, may: list<string>, name: ?string}|null
     */
    private static function line(string $line, bool $old): ?array
    {
        $l = (string) preg_replace('/[\p{Mn}ـ]+/u', '', Digits::latin($line));
        if (! preg_match('/\d/', $l)) return null;
        $cur = implode('|', self::SURE) . '|' . self::UNSURE;
        [$a, $z] = ['(?<![\p{L}\p{N}.,،٬٫\'’/])', '(?![\p{L}\p{N}])'];
        $n = (int) preg_match_all("~{$a}(?:(?<n1>" . self::NUMBER . ")\s?(?<c1>{$cur}){$z}|(?<c2>{$cur})\s?(?<n2>" . self::NUMBER . ')(?![\p{L}\p{N}]|[.,،٬٫\'’/]\d))~u', $l, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE);
        // رقمٌ وعملةٌ في سطرٍ ولم يُقرآ معاً: «١٬٢٠ د.ك»، «٥ آلاف دينار»
        if ($n === 0) return preg_match("~(?<![\p{L}\p{N}])(?:{$cur}){$z}~u", $l) === 1 ? ['no' => $old ? 'old' : 'amount'] : null;
        if ($old || preg_match(self::OLD, $l)) return ['no' => 'old'];
        if (mb_strlen($line) > self::PASSAGE) return ['no' => 'name'];
        if (preg_match(self::OTHER, $l)) return ['no' => 'other'];
        if ($n > 1) return ['no' => 'two'];
        $whole = (string) $m[0][0][0];
        $before = substr($l, 0, (int) $m[0][0][1]);
        $after = substr($l, (int) $m[0][0][1] + strlen($whole));
        if (preg_match('~\d\s*(?:-|–|—|‐|−|\~|/|إلى|الى|حتى|أو|او|و|to|or)\s*$|(?:^|\s)(?:من|ابتداء من|تبدأ من|يبدأ من|بداية من|ابتداء|يبدأ|تبدأ|حتى|لغاية|أقل من|أكثر من|فوق|تحت|حوالي|نحو|تقريبا|بين|from|starting at|starts at|starting|up to|as low as|under|over|about|between|approx\.?)\s*:?\s*$|[\~≈<>≤≥+]\s*$~iu', $before)
            || preg_match('~^\s*(?:-|–|—|‐|−|\~|/|إلى|الى|حتى|أو|او|و|to|or)\s*\d|^\s*(?:\+|فأكثر|فما فوق|تقريبا|and up|or more)~iu', $after)) return ['no' => 'range'];
        // «١ ٢٠٠» ألفٌ ومئتان أم رقمان؟ و«٣ × ١٠» و«٣ بـ ١٠» ثمنُ عدّة. و«‎-١٠» ليس سعراً
        if (preg_match('~\d[\s\'’]*$|\d\s*(?:قطع|حبات)?\s*(?:[x×*]|ب|for)\s*$|(?:^|\s)[-−]$~iu', $before) || preg_match('~^[\s\'’]*\d|^\s*[x×*]\s*\d~iu', $after)) return ['no' => 'amount'];
        $word = (string) ($m[0]['c1'][0] ?? $m[0]['c2'][0]);
        $code = null;
        foreach (self::SURE as $c => $as) if (preg_match("~^(?:{$as})$~u", $word)) $code = $c;
        $may = $code !== null ? [$code] : self::may($word);
        $amount = self::amount((string) ($m[0]['n1'][0] ?? $m[0]['n2'][0]), $code ?? ($may !== [] && array_diff($may, self::THREE) === [] ? $may[0] : null));
        // «EUR 42» مقاسُ حذاء
        if ($amount === null || (isset($m[0]['c2'][0]) && strtoupper($word) === 'EUR' && preg_match('/^(?:3[4-9]|4\d|50)\.000$/', $amount))) return ['no' => 'amount'];
        [$b, $e] = [self::name($before), self::name($after)];
        // كلامٌ قبله وكلامٌ بعده: لأيِّهما هو؟
        if ($b !== '' && $e !== '' && ! preg_match('~^\s*(?:/|\(|لكل|في|شهري|سنوي|شامل|غير شامل|per|each|a |an |incl|excl|\+)~iu', $after)) return ['no' => $code === null ? 'currency' : 'name'];
        $name = $b !== '' ? $b : $e;

        return ['amount' => $amount, 'currency' => $code, 'may' => $may, 'name' => $name === '' || self::only($name, self::VARIANTS) ? null : self::asWritten($line, $name)];
    }

    /**
     * اسمُ سعرٍ لا اسمَ في سطره: من أصغر صندوقٍ فيه كلامٌ غيرُه. وصندوقٌ فيه سعران أو اسمان لا يقول لأيِّهما هو.
     *
     * @param  list<array{text: string, in: list<int>, head: bool, old: bool}>  $lines
     * @param  array<int, ?array<string, mixed>>  $read
     * @param  array<int, list<int>>  $holds
     * @return array{0: ?string, 1: ?string} لماذا لا يُعرف، والاسم
     */
    private static function around(array $lines, array $read, array $holds, int $i): array
    {
        foreach (array_reverse($lines[$i]['in']) as $box) {
            $names = $heads = [];
            $prices = $short = 0;
            foreach ($holds[$box] as $j) {
                if ($j === $i) continue;
                $no = $read[$j]['no'] ?? null;
                if ($read[$j] !== null) {
                    if (! in_array($no, ['old', 'other'], true)) $prices++;
                    continue;
                }
                $t = $lines[$j]['text'];
                $words = count(preg_split('/\s+/u', $t) ?: []);
                // «السعر السابق» في سطرٍ وحدَه، والسعرُ تحته
                if (abs($j - $i) === 1 && $words <= 4 && ! $lines[$j]['head'] && preg_match(self::OLD, $p = (string) preg_replace('/[\p{Mn}ـ]+/u', '', $t))) return ['old', null];
                if (abs($j - $i) === 1 && $words <= 6 && ! $lines[$j]['head'] && preg_match(self::OTHER, $p ?? $t)) return ['other', null];
                if (preg_match('~^(?:يبدأ من|تبدأ من|ابتداء من|من|from|starting at|starts at)\s*:?$~iu', (string) preg_replace('/[\p{Mn}ـ]+/u', '', $t)) && $j === $i - 1) return ['range', null];
                $name = self::name($t);
                if ($name === '') continue;
                if ($lines[$j]['head']) $heads[] = $name;
                elseif ($words < 6) $short++;
                $names[] = $name;
            }
            if ($prices > 0) return ['name', null];
            if ($names === []) continue;
            if (count($names) === 1) return self::only($names[0], self::VARIANTS) || mb_strlen($names[0]) > 120 ? ['name', null] : [null, $names[0]];

            return count($heads) === 1 && $short === 0 && mb_strlen($heads[0]) <= 120 ? [null, $heads[0]] : ['name', null];
        }

        return ['name', null];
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

    /** أسعرُ شهرٍ أم سنةٍ أم مرّة؟ */
    public static function period(string $passage): string
    {
        return match (true) {
            preg_match('~شهري|/\s?شهر|في الشهر|لكل شهر|per month|monthly|/\s?mo\b~iu', $passage) === 1 => 'month',
            preg_match('~سنوي|/\s?سنة|في السنة|لكل سنة|per year|yearly|annually|/\s?yr\b~iu', $passage) === 1 => 'year',
            default => 'once',
        };
    }

    private static function amount(string $n, ?string $currency): ?string
    {
        // «1.200 ر.س»: ألفٌ ومئتان أم واحدٌ وخُمس؟ و«12,500 د.ك»: اثنا عشر ونصفٌ أم ألوف؟ لا يُقال
        if (preg_match('/\.\d{3}$/', $n) && ! str_contains($n, ',') && ! in_array($currency, self::THREE, true)) return null;
        if (preg_match('/^\d{1,3},\d{3}$/', $n) && in_array($currency, [null, ...self::THREE], true)) return null;
        $a = BigDecimal::of(strtr($n, [',' => '', '٬' => '', '٫' => '.']));

        return $a->isZero() ? null : (string) $a->toScale(3);
    }

    /** ما يحتمله لفظٌ لا يعيّن العملة @return list<string> */
    private static function may(string $word): array
    {
        return match (true) {
            preg_match('~^(?:دينار|دنانير)~u', $word) === 1 => self::THREE,
            preg_match('~^(?:ريال|﷼|SR|\x{20C1})~u', $word) === 1 => ['SAR', 'QAR', 'OMR'],
            preg_match('~^(?:درهم|دراهم)~u', $word) === 1 => ['AED'],
            preg_match('~^(?:جنيه|LE$)~u', $word) === 1 => ['EGP', 'GBP'],
            $word === '£' => ['GBP', 'EGP'],
            $word === '$', preg_match('~^دولار~u', $word) === 1 => ['USD'],
            default => [],
        };
    }

    /** الاسمُ بلا ما يحيط بالسعر من كلام. والفارغُ لا اسمَ فيه */
    private static function name(string $s): string
    {
        $s = trim((string) preg_replace('/[\p{Mn}ـ]+/u', '', $s));
        $trim = '[\s:：|·•،,;؛\-–—/()\[\]*]+';
        for ($i = 0; $i < 6; $i++) {
            $was = $s;
            $s = (string) preg_replace(["~^{$trim}|{$trim}$~u", '~(?<![\p{L}\p{N}])(?:' . self::LABELS . ')$~iu', '~^(?:السعر|سعر|الثمن|price|only|now|فقط|الآن|month|year|شهريا|سنويا|شهر|سنة)(?![\p{L}\p{N}])~iu'], '', $s);
            if ($s === $was) break;
        }

        return preg_match_all('/\p{L}/u', $s) >= 2 && ! self::only($s, self::LABELS) ? mb_substr($s, 0, 200) : '';
    }

    /** أليس فيه إلا هذه الكلماتُ وأرقام؟ */
    private static function only(string $s, string $words): bool
    {
        return trim((string) preg_replace(['~(?<![\p{L}\p{N}])(?:' . $words . ')(?![\p{L}\p{N}])~iu', '/[^\p{L}]+/u'], ' ', $s)) === '';
    }

    /** الاسمُ كما في السطر بحركاته وأرقامه، إن وُجد فيه */
    private static function asWritten(string $line, string $name): string
    {
        $re = implode('[\p{Mn}ـ]*', array_map(static fn ($c) => ctype_digit($c) ? '(?:' . $c . '|' . Digits::arabic($c) . '|' . mb_chr(0x06F0 + (int) $c) . ')' : preg_quote($c, '~'), mb_str_split($name)));

        return preg_match("~{$re}[\p{Mn}]*~u", $line, $m) === 1 ? $m[0] : $name;
    }

    /** أيصف الاسمان شيئاً واحداً؟ كلماتُ أحدهما كلُّها في الآخر */
    private static function alike(string $a, string $b): bool
    {
        [$a, $b] = array_map(static fn ($s) => array_filter(preg_split('/[^\p{L}\p{N}]+/u', hub_ar_norm($s)) ?: []), [$a, $b]);

        return $a !== [] && $b !== [] && (array_diff($a, $b) === [] || array_diff($b, $a) === []);
    }

    /** @return list<array{name: string, amount: string, currency: string}> */
    private static function declared(string $html): array
    {
        $out = [];
        preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $m);
        foreach (array_slice($m[1], 0, 20) as $json) {
            $walk = static function (mixed $x, string $name) use (&$walk, &$out): void {
                if (! is_array($x) || count($out) >= 200) return;
                $mine = is_string($x['name'] ?? null) ? trim(html_entity_decode(strip_tags($x['name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
                $name = $mine !== '' && ! in_array('Offer', (array) ($x['@type'] ?? []), true) ? $mine : ($name !== '' ? $name : $mine);
                $price = $x['price'] ?? null;
                $c = strtoupper(is_string($x['priceCurrency'] ?? null) ? $x['priceCurrency'] : '');
                if ($name !== '' && isset(self::SURE[$c]) && (is_string($price) || is_int($price) || is_float($price)) && preg_match('/^\d{1,12}(\.\d{1,3})?$/', $p = trim((string) $price)) && ! BigDecimal::of($p)->isZero()) $out[] = ['name' => mb_substr($name, 0, 200), 'amount' => $p, 'currency' => $c];
                foreach ($x as $k => $y) if (is_array($y)) $walk($y, $name);
            };
            $walk(json_decode(trim($json), true, 24), '');
        }

        return $out;
    }
}
