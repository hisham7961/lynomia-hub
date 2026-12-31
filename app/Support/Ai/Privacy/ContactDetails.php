<?php

namespace App\Support\Ai\Privacy;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/Minimiser.php (scrubContacts)
 *
 * الهاتفُ والبريدُ والهويةُ والحسابُ والبطاقةُ في نصٍّ كتبه إنسان. ثمانِ خاناتٍ أو أكثرُ رقمُ شخصٍ حتى يقول ما حولها غيرَ
 * ذلك: مبلغٌ أو كميةٌ أو مرجعٌ أو باركودٌ أو تاريخٌ أو مدى. ويُسأل أقربُ ما كُتب قبلها: «الفاتورة 202600018822» مرجعٌ، و«فاتورة العميل
 * 99887766» هاتف. وما لا يقول ما حوله شيئاً يُعدّ رقمَ شخص.
 */
final class ContactDetails
{
    private const LATIN = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    private const EMAIL = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u';

    private const IBAN = '/(?<![A-Za-z0-9])[A-Za-z]{2}[0-9]{2}(?: ?[A-Za-z0-9]{4}){2,7}(?: ?[A-Za-z0-9]{1,3})?(?![A-Za-z0-9])/u';

    /** رمزُ الدولة وطولُ آيبانها: به يُعرف المكتوبُ بحروفٍ صغيرة، ولا يُحسب رمزٌ عشوائيٌّ آيباناً */
    private const IBAN_LENGTHS = 'AD24 AE23 AL28 AT20 AZ28 BA20 BE16 BG22 BH22 BR29 BY28 CH21 CR22 CY28 CZ24 DE22 DK18 DO28 EE20 EG29 ES24 FI18 FO18 FR27 GB22 GE22 GI23 GL18 GR27 GT28 HR21 HU28 IE22 IL23 IQ23 IS26 IT27 JO30 KW30 KZ20 LB28 LC32 LI21 LT20 LU20 LV21 LY25 MC27 MD24 ME22 MK19 MR27 MT31 MU30 NL18 NO15 PK24 PL28 PS29 PT25 QA29 RO24 RS22 SA24 SC31 SE24 SI19 SK24 SM27 TN24 TR26 UA29 VA22 VG24 XK20';

    /** رقمُ جوازٍ أوّلُه حرف */
    private const PASSPORT = '/(?:جواز|passport)[^0-9\n]{0,24}?(?<![A-Za-z])\K[A-Za-z]{1,2}[0-9]{6,9}(?![A-Za-z0-9])/iu';

    /** معرّفٌ أو بصمة، أو تاريخٌ ووقتُه: ليس فيها رقمُ أحد، وتُمحى قبل البحث فلا تلتصق بما بعدها */
    private const CODES = '/(?<![A-Za-z0-9])(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|(?=[0-9]*[a-f])[0-9a-f]{16,})(?![A-Za-z0-9])'
        . '|(?<![0-9])(?:(?:19|20)[0-9]{2}([-\/. ])(?:0?[1-9]|1[0-2])\1(?:0?[1-9]|[12][0-9]|3[01])|(?:0?[1-9]|[12][0-9]|3[01])([-\/. ])(?:0?[1-9]|1[0-2])\2(?:19|20)[0-9]{2})(?![0-9])(?:[T ][0-9]{1,2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]+)?)?)?/iu';

    /** ما يفصل مجموعات الرقم الواحد، ومنه ما يلصقه واتساب ولا يُرى */
    private const GAP = '[ \-()\x{A0}\x{2007}\x{2009}\x{202F}\x{2010}-\x{2015}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]{1,4}';

    /** رقمٌ طويلٌ وقبله مفتاحُ دولته إن كُتب، أو مجموعاتٌ تفصلها نقطة، أو مجموعاتٌ قصيرة، أو سبعُ خانات */
    private const NUMBER = '/(?<![0-9])(?:(?:(?:\+|\(\+?|(?=00))[0-9]{1,5}' . self::GAP . ')?\+?[0-9]{8,}'
        . '|\+?[0-9]{2,4}(?:\.[0-9]{2,4}){2,4}(?!\.?[0-9])'
        . '|(?:\+|\(\+?)?[0-9]{1,7}(?:' . self::GAP . '[0-9]{1,7}(?![0-9]))+'
        . '|[0-9]{7}(?![0-9]))/u';

    /** يقول إن الرقم بعده لشخص */
    private const A_PERSONS = 'هاتف|جوال|موبا?يل|محمول|نقال|خلوي|واتس|تلي?فون|رقم(?:ه|ها|هم|ي|ك|نا)(?!\p{L})|[اأإين]تصل|اتصال|كلم|راسل|تواصل|هوي|[اإ]قام|جواز|مدني|حساب|بطاق|[اآأ]يبان'
        . '|phone|mobile|msisdn|iban|whats|wa\.me|passport|iqama|(?<![A-Za-z])(?:mob|cell|gsm|tel|telephone|call|contact|sms|civil|national|account|acct|card)(?![a-z])';

    /** وهذا صاحبُه، ما لم يُقل بعده «رقم»: «فاتورة العميل رقم 12» رقمُ الفاتورة */
    private const SOMEONE = '(?:عميل|زبون|موظف|مورد|مندوب|مدير|صاحب|السيد|الأستاذ|المهندس|الدكتور|customer|client|employee|supplier|owner)(?!.*(?:رقم|number|no(?![a-z])))';

    /** يقول إن الرقم بعده مرجعٌ لا يخصّ أحداً */
    private const A_REFERENCE = 'فاتورة|فواتير|طلب|طلبية|طلبات|[أا]مر|أوامر|تذكرة|تذاكر|عقد|عقود|قيد|قيود|سند|سندات|مرجع|مراجع|[إا]يصال|[إا]يصالات|شحنة|شحنات|شيك|شيكات|باركود|تسلسلي|سيريال|رخصة|ترخيص|ضريبي|تجاري|مشروع|مشاريع|مهمة|مهام|معاملة|معاملات|صنف|أصناف|منتج|منتجات|قطعة|[إا]صدار|نسخة'
        . '|invoices?|bills?|orders?|tickets?|contracts?|references?|refs?|receipts?|serial|barcode|sku|tracking|shipments?|cheques?|licen[cs]e|projects?|tasks?|items?|version|build';

    /** أو مبلغٌ أو كمية */
    private const AN_AMOUNT = 'مبلغ|مبالغ|قيمة|قيمت|ميزانية|ميزانيت|ميزانيات|[إا]جمالي|مجموع|رصيد|أرصدة|سعر|أسعار|تكلفة|تكلفت|تكاليف|كلفة|كلفت|[إا]يراد|[إا]يرادات|مبيعات|مشتريات|مصروف|مصروفات|مصاريف|ربح|أرباح|خسارة|خسائر|دين|ديون|مدفوعات|تحصيل|دفعنا|بعنا|صرفنا|كسبنا|خسرنا|فوق|تحت|[أا]كثر من|[أا]قل من|[أا]كبر من|[أا]صغر من|[يتن]?تجاوز|بين|حتى|نحو|حوالي|قرابة|عدد|كمية|سقف|هدف|المستهدف|مشاهدات|زيارات'
        . '|amounts?|amt|budget|total|sum|balance|prices?|costs?|revenues?|sales|expenses?|profits?|loss|over|above|below|under|exceeds?|between|than|qty|quantity|count|limit|target|views|visits';

    /** ما يصل الكلمةَ برقمها. واسمٌ بينهما ليس منه: «طلب سالم 99887766» هاتفُه */
    private const JOINING = '(?:[^\p{L}0-9]|(?<!\p{L})(?:(?:ال|لل)\p{L}++|ب?رقم|هو|هي|كانت?|بلغت?|[يت]بلغ|وصلت?|من|في|عن|على|عام|سنة|شهر|is|was|were|of|in|the|no|nr|num|number|id)(?!\p{L})|(?<![0-9])(?:19|20)[0-9]{2}(?![0-9])){0,24}';

    private const CURRENCY = 'د\.? ?ك|ر\.? ?س|د\.? ?[إا]|دينار|دنانير|ريال|درهم|دراهم|دولار|يورو|جنيه|ليرة|فلس|KWD|SAR|AED|USD|EUR|QAR|BHD|OMR|EGP|JOD|GBP|K\.?D';

    /** ما يلي مبلغاً أو كمية */
    private const COUNTED = '/^[\s\x{A0}]{0,2}(?:[$€£%٪]|(?:' . self::CURRENCY . '|[أا]لف|آلاف|مليون|ملايين|مليار|قطعة|وحدة|زيارة|مشاهدة|متابع|نقرة|ظهور|users|views|visits|units|rows|records|bytes|followers|clicks)(?:ا|اً|ات|ين)?(?!\p{L}))/iu';

    /** @return list<array{0: string, 1: int}> كلُّ واحدٍ وموضعُه بالبايت، بترتيب ورودها */
    public static function in(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');
        // الأرقامُ العربيةُ تُقرأ لاتينيةً، وكلٌّ منها أقصرُ ببايت: تُحفظ مواضعُها ليعود الموضعُ إلى النصِّ كما كُتب
        preg_match_all('/[٠-٩۰-۹]/u', $text, $m, PREG_OFFSET_CAPTURE);
        $shorter = array_map(fn (array $d, int $i) => $d[1] - $i, $m[0], array_keys($m[0]));
        // وسطرٌ جديدٌ داخل JSON حرفان، فلا يلتصق ثانيهما برقمٍ بعده
        $read = (string) preg_replace(['/\\\\\\\\(*SKIP)(*F)|\\\\[nrtbf]/', '/\\\\\\//'], ["\n ", '//'], strtr($text, self::LATIN));

        $found = [];
        foreach ([self::EMAIL, self::IBAN, self::PASSPORT] as $re) {
            preg_match_all($re, $read, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$v, $at]) {
                if ($re === self::IBAN && ! self::isIban($v)) continue;
                $found[$at] = $v;
                $read = substr_replace($read, str_repeat('|', strlen($v)), $at, strlen($v));
            }
        }
        $read = (string) preg_replace_callback(self::CODES, fn (array $c) => str_repeat('|', strlen($c[0])), $read);

        preg_match_all(self::NUMBER, $read, $m, PREG_OFFSET_CAPTURE);
        [$end, $is] = [0, false];
        foreach ($m[0] as [$v, $at]) {
            // «الفواتير 20260001 إلى 20260050» قائمةٌ واحدة، وما قيل عن أوّلها يُقال عن الباقي
            $same = $end > 0 && preg_match('/^ ?(?:إلى|الى|حتى|و|أو|او|to|and|or|[-–،,|\/]) ?$/u', substr($read, $end, $at - $end)) === 1 && preg_match('/[0-9]{7}/', $v) === 1;
            if (! $same) $is = self::isPersonal($v, $read, $at);
            $end = preg_match('/[0-9]{7}/', $v) === 1 ? $at + strlen($v) : 0;
            if ($is) $found[$at] = $v;
        }
        ksort($found);

        $out = [];
        $n = 0;
        foreach ($found as $at => $v) {
            while (($shorter[$n] ?? PHP_INT_MAX) < $at) $n++;
            $from = $at + $n;
            while (($shorter[$n] ?? PHP_INT_MAX) < $at + strlen($v)) $n++;
            $out[] = [substr($text, $from, $at + strlen($v) + $n - $from), $from];
        }

        return $out;
    }

    private static function isIban(string $v): bool
    {
        $v = str_replace(' ', '', $v);
        if ($v === strtoupper($v)) return preg_match_all('/[0-9]/', $v) >= 8;

        return str_contains(self::IBAN_LENGTHS, strtoupper(substr($v, 0, 2)) . strlen($v));
    }

    private static function isPersonal(string $number, string $read, int $at): bool
    {
        $after = mb_scrub(substr($read, $at + strlen($number), 40), 'UTF-8');
        preg_match_all('/[0-9]+/', $number, $m);
        $groups = $m[0];
        $digits = implode('', $groups);
        $size = strlen($digits);
        // «2025-2026» سنوات
        if ($size < 7 || preg_match(self::COUNTED, $after) === 1 || array_filter($groups, fn (string $g) => preg_match('/^(?:19|20)[0-9]{2}$/', $g) !== 1) === []) return false;
        if (str_contains($number, '.') && strlen((string) end($groups)) !== 4) return false;

        [$whose, $touching] = self::said($read, $at);
        if ($whose === true && $touching) return true;

        // جزءٌ من رمزٍ (SO-00012345، #12345678) أو رابطٍ أو كسرٍ عشريّ
        if (preg_match('/(?:[A-Za-z#_][A-Za-z0-9\-\/_.#=?&]*|(?<![0-9])[0-9]{1,6}[\/_]{1,2}|[0-9]\.)$/', substr($read, max(0, $at - 80), min(80, $at))) === 1) return false;
        if (preg_match('/^(?:[-_]?[A-Za-z]|[\/_]{1,2}[0-9]{1,6}(?![0-9])|\.[0-9]|,[0-9]{1,3}(?![0-9]))/', $after) === 1) return false;
        // و«20261230» تاريخ
        if (count($groups) === 1 && preg_match('/^(?:19|20)[0-9]{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12][0-9]|3[01])(?:[0-9]{6})?$/', $digits) === 1) return false;

        if ($whose === true) return true;
        if ($size < 8) return false;
        if (preg_match('/^\(?\+/', $number) === 1 || (preg_match('/^0[1-9]/', $digits) === 1 && $size >= 9 && $size <= 12)) return true;
        if ($whose === false || self::isBarcode($digits)) return false;
        if (count($groups) === 1) return $size <= 20 && preg_match('/^000|0{5}$/', $digits) !== 1;

        return ! self::isAmountOrRange($groups, $number) && count($groups) <= 6 && min(array_map('strlen', array_slice($groups, strlen($groups[0]) === 1 && count($groups) > 2 ? 1 : 0))) >= 2;
    }

    /** ثلاثَ عشرةَ خانةً يصحّ رقمُ تحقّقها. وما أوّلُه مفتاحُ دولةٍ هاتفُها بهذا الطول (00، 96، 234، 880) يبقى رقمَ شخص */
    private static function isBarcode(string $digits): bool
    {
        if (preg_match('/^(?!0|96|234|880)[0-9]{13}$/', $digits) !== 1) return false;
        $sum = 0;
        foreach (str_split($digits) as $i => $d) $sum += (int) $d * ($i % 2 === 0 ? 1 : 3);

        return $sum % 10 === 0;
    }

    /** «12 500 000» مبلغ، و«1000 - 5000» مدى، و«2026-00012» رقمُ مستند. و«2222 3333» هاتف @param non-empty-list<string> $groups */
    private static function isAmountOrRange(array $groups, string $number): bool
    {
        [$first, $second] = [$groups[0], $groups[1] ?? ''];
        if (strlen($first) <= 3 && array_filter(array_slice($groups, 1), fn (string $g) => strlen($g) !== 3) === []) return true;
        if (count($groups) !== 2) return false;

        return (preg_match('/^(?:19|20)[0-9]{2}$/', $first) === 1 && $second[0] === '0')
            || (str_contains($number, '-') && (int) $first < (int) $second && (int) $first % 10 === 0 && (int) $second % 10 === 0);
    }

    /**
     * ما يقوله أقربُ ما كُتب قبل الرقم: `true` لشخص، و`false` لغير شخص، و`null` لا يقول. ومعه: أيلاصقه؟
     *
     * @return array{0: ?bool, 1: bool}
     */
    private static function said(string $read, int $at): array
    {
        $upTo = fn (int $end): string => (string) preg_replace('/^[\x80-\xBF]+/', '', substr($read, max(0, $end - 200), min(200, $end)));
        // قيمةٌ بلا اقتباسٍ في JSON عددٌ لا نصّ، واسمُها يقول ما هي: `"amount":12500000` و`"series":[12500000,…`
        $open = (int) strrpos($read, '[', $at - strlen($read));
        $list = $open > 0 && strspn($read, "0123456789.,- \n", $open + 1, $at - $open - 1) === $at - $open - 1;
        if (preg_match('/"([^"\\\\]{1,60})"\s*:\s*-?$/u', $upTo($list ? $open : $at), $m) === 1) {
            $is = preg_match('/' . self::A_PERSONS . '/iu', $m[1]) === 1;

            return [$is, $is];
        }

        // من سطره وحدَه، وبلا تشكيل
        $near = $upTo($at);
        $near = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]+/u', '', substr($near, (int) strrpos("\n" . $near, "\n")));

        if (preg_match('/(?:' . self::A_PERSONS . ')\p{L}{0,3}[^0-9\p{L}]{0,4}$/iu', $near) === 1) return [true, true];
        $word = '/(?<!\p{L})[وفبلك]?(?:ال|لل)?(?:(?<ref>' . self::A_REFERENCE . ')|' . self::AN_AMOUNT . ')(?:ها?|هم|نا|ي|ك|تها?|تنا|ت)?(?!\p{L})(?<then>' . self::JOINING . ')$/iu';
        if (preg_match($word, $near, $m) === 1 && preg_match('/' . self::A_PERSONS . '|' . self::SOMEONE . '/iu', $m['then']) !== 1
            // لا يُقال لمبلغٍ «رقم»
            && ($m['ref'] !== '' || preg_match('/رقم|number|(?<!\p{L})no(?!\p{L})/iu', $m['then']) !== 1)) return [false, false];
        if (preg_match('/(?:[$€£]|(?<!\p{L})(?:' . self::CURRENCY . '))[\s\x{A0}]?$/iu', $near) === 1) return [false, false];

        return [preg_match('/(?:' . self::A_PERSONS . ')[^0-9]{0,28}$/iu', $near) === 1 ? true : null, false];
    }
}
