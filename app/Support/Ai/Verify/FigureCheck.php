<?php

namespace App\Support\Ai\Verify;

/**
 * **كلُّ رقمٍ في الجواب يُقابَل بما قيس** — يُستخرج الرقمُ من النصّ ويُسمّى ما لا مقيسَ له.
 *
 * المطابقةُ بالقيمة لا بالكتابة: `412556.23` و`412,556.230` و«٤١٢ ألفاً» مقرَّبةً رقمٌ واحد. والمالُ لا يصحّ إلّا
 * بعملته. والرقمُ المقرَّبُ يُقبل ما بقيت خاناتُه المعنويّة، والهبوطُ يُكتب بلا إشارته.
 *
 * **والفرقُ عن الأصل** (عيبُ الجرد P-01): كان يعفي كلَّ عددٍ صحيحٍ دون الألف بلا وحدة، وأكثرُ أرقامِ Hub أعدادٌ
 * صغيرة («٣٧ مهمة متأخرة»). فهنا تُفحص كلُّها، ولا يُعفى إلّا ما يدلّ سياقُه أنّه ليس عدّاً: ترتيبٌ أو نافذةٌ
 * أو رتبة ({@see self::isOrdinary()}). والتواريخُ وترقيمُ القوائمِ والمراجعُ يحجبها {@see AnswerFigures} قبله.
 *
 * وفصلُ المتوقَّعِ عن المقيس في {@see AnswerFigures::expectedAsMeasured()}: يعيده صاحبُه في `measured` ومعه `expected`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/FigureCheck.php
 */
final class FigureCheck
{
    /** قبل الرقم مباشرةً: ترتيبٌ أو نافذةٌ أو رتبة — لا عدُّ شيءٍ قيس. مطويّةٌ كما في {@see Text::fold()} */
    private const BEFORE_ORDINARY = '/(?<![\p{L}])[وفبلك]?(?:ال)?(?:افضل|اعلي|اكبر|اقل|اول|اخر|اهم|احدث|اقدم|ابرز|اقرب|ادني|اسوا|اطول|اقصر|خلال|غضون|كل'
        .'|ربع|اسبوع|مرحله|بند|خطوه|فصل|نسخه|اصدار|قسم|صفحه|ماده|دور|طابق|فئه|رقم|ساعه|يوم|شهر|نقطه|خيار|سنه|عام|مصدر'
        .'|top|last|first|past|next|previous|within|every|each|quarter|week|phase|step|stage|page|section|version|item|no\.?|number|day|option|chapter|source)(?: ال)?(?: ?[(:#])? ?$/u';

    /** قبل عددٍ بشكلِ سنة: يقول إنّه عدّ */
    private const BEFORE_COUNT = '/(?<![\p{L}])[وفبلك]?(?:ال)?(?:عدد|عددها|عددهم|اجمالي|مجموع|لدينا|لديك|لديكم|لديه|بلغ|بلغت|يبلغ|يوجد|توجد|هناك|وجدت|total|count|have|has|are|were|found):? ?$/u';

    /** أبعدُ ما يُقرأ قبل الرقم من سياقِه بالبايت */
    private const CONTEXT = 80;

    /**
     * Currency codes as they are written beside a figure.
     *
     * A fixed list and not a lookup: this class does no I/O and holds no opinion about which
     * currencies the business uses. What is being recognised is a shape in prose — "950 KWD" —
     * and a code the list does not know simply leaves the number bare, which is how this class
     * read every small number before.
     */
    private const CODES = '(?:KWD|BHD|OMR|JOD|SAR|AED|QAR|USD|EUR|GBP|CHF|CAD|AUD|JPY|CNY|INR'
        .'|PKR|EGP|IQD|LBP|SYP|YER|TRY|MAD|TND|DZD|LYD|SDG|SEK|NOK|DKK|RUB|ZAR|SGD|HKD|MYR'
        .'|THB|IDR|PHP|BDT|LKR|NPR|KRW|BRL|MXN|NGN|KES)';

    /** Currency symbols, and the words a currency is written with. */
    private const MONEY = '(?:\\$|\x{20AC}|\x{00A3}|\x{00A5}|\x{FDFC}'
        .'|\x{062F}\.\x{0643}|\x{0631}\.\x{0633}|\x{062F}\.\x{0625}|\x{0631}\.\x{0642}'
        .'|\x{062F}\x{064A}\x{0646}\x{0627}\x{0631}|\x{062F}\x{0648}\x{0644}\x{0627}\x{0631}'
        .'|\x{0631}\x{064A}\x{0627}\x{0644}|\x{062F}\x{0631}\x{0647}\x{0645}'
        .'|يورو|جنيه|دنانير|دراهم|(?i:dinars?|dollars?|euros?|riyals?|rials?|dirhams?)(?![\p{L}]))';

    /**
     * The currencies a sign or a word may stand for. Several share most of them, and which one was meant
     * is not guessed: an amount passes where it was measured in any.
     */
    private const STANDS_FOR = [
        '\\$|dollars?(?![\p{L}])|دولار' => ['USD', 'CAD', 'AUD', 'SGD', 'HKD', 'MXN'],
        '€|euros?(?![\p{L}])|يورو' => ['EUR'],
        '£|pounds?(?![\p{L}])|جنيه' => ['GBP', 'EGP', 'LBP', 'SYP', 'SDG'],
        '¥' => ['JPY', 'CNY'],
        '﷼|riyals?(?![\p{L}])|rials?(?![\p{L}])|ريال' => ['SAR', 'QAR', 'OMR', 'YER'],
        'dinars?(?![\p{L}])|دينار|دنانير' => ['KWD', 'BHD', 'IQD', 'JOD', 'LYD', 'TND', 'DZD'],
        'dirhams?(?![\p{L}])|درهم|دراهم' => ['AED', 'MAD'],
        'د\.ك' => ['KWD'], 'ر\.س' => ['SAR'], 'د\.إ' => ['AED'], 'ر\.ق' => ['QAR'],
    ];

    /** A percent sign, or the words for one. */
    private const PERCENT = '(?:%|\x{066A}|percent\\b|per cent\\b|pct\\b'
        .'|\x{0628}\x{0627}\x{0644}\x{0645}\x{0626}\x{0629}'
        .'|\x{0628}\x{0627}\x{0644}\x{0645}\x{0627}\x{0626}\x{0629}'
        .'|\x{0641}\x{064A} \x{0627}\x{0644}\x{0645}\x{0626}\x{0629}'
        .'|\x{0641}\x{064A} \x{0627}\x{0644}\x{0645}\x{0627}\x{0626}\x{0629})';

    /** One digit, Latin or Arabic-Indic. `\d` under `/u` is ASCII-only without `(*UCP)`. */
    private const DIGIT = '[\\d\\x{0660}-\\x{0669}]';

    /** What may separate the thousands groups of one number. All of these `normalise()` strips. */
    private const GROUPER = '[,\\x{066C} \\x{00A0}\\x{202F}]';

    /**
     * A number as prose writes it: grouped, spaced, Latin or Arabic-Indic digits.
     *
     * A separator is only part of the number when it actually separates *groups of three*. The
     * looser form — any run of digits, commas and spaces — swallowed the punctuation in
     * "quarter 3, 2025" into a single figure of `32025`, which is neither small nor a year, so
     * both exemptions missed it and an ordinary sentence listing years was reported to the
     * owner as an unmeasured figure. The alternation reads a properly grouped number first and
     * falls back to a plain run of digits, so "2024, 2025 and 2026" is three years and
     * "412,556.230" is still one figure.
     */
    private const PATTERN = '/(?:(?<![\p{L}\p{N}])-)?(?:'.self::DIGIT.'{1,3}(?:'.self::GROUPER.self::DIGIT.'{3})+(?!'.self::DIGIT.')'
        .'|'.self::DIGIT.'+)(?:[.\\x{066B}]'.self::DIGIT.'+)?/u';

    /** What may sit between a figure and its unit: a space, an nbsp, a bidi isolate. */
    private const GAP = '[ \x{00A0}\x{202F}\x{2066}-\x{2069}]{0,2}';

    /**
     * The words that multiply a figure, and by how much.
     *
     * *"Revenue last month was 12 million KWD."* The currency was two characters past the
     * digits and `carriesUnit()` looks at most two characters past them, so the unit was
     * invisible, `12` fell through to the small-whole-number exemption, and the single most
     * consequential sentence a model can write — an executive figure in round millions —
     * reached the owner with no unverified-figures note beside it. The same sentence with the
     * currency written first, or with no currency at all, was exempt for the same reason.
     *
     * So a scale word does two things here. It is allowed to stand between a figure and its
     * unit, and on its own it marks a bare number as a claim about a magnitude rather than a
     * count — "cash on hand is 450 thousand" is not a list position.
     *
     * And it is applied: `12 million` is checked against twelve million, so measuring that
     * figure matches the sentence. Without the multiplication the fix would turn every
     * correctly reported round figure into an unverified one, which is noise rather than doubt.
     */
    private const SCALES = [
        'thousand' => 1000, 'thousands' => 1000, 'k' => 1000,
        'million' => 1000000, 'millions' => 1000000, 'm' => 1000000, 'mn' => 1000000,
        'billion' => 1000000000, 'billions' => 1000000000, 'bn' => 1000000000,
        'trillion' => 1000000000000, 'trillions' => 1000000000000,
        // ألف, الف, آلاف — a thousand and its plural, with and without the hamza.
        "\u{0623}\u{0644}\u{0641}" => 1000,
        "\u{0627}\u{0644}\u{0641}" => 1000,
        "\u{0622}\u{0644}\u{0627}\u{0641}" => 1000,
        // ألفا, الفا, with or without its marks: behind a number of eleven and more.
        "\u{0623}\u{0644}\u{0641}\u{0627}" => 1000, "\u{0627}\u{0644}\u{0641}\u{0627}" => 1000,
        "\u{0623}\u{0644}\u{0641}\u{064B}\u{0627}" => 1000, "\u{0623}\u{0644}\u{0641}\u{0627}\u{064B}" => 1000,
        "\u{0627}\u{0644}\u{0641}\u{064B}\u{0627}" => 1000, "\u{0627}\u{0644}\u{0641}\u{0627}\u{064B}" => 1000,
        // مليونا, مليارا
        "\u{0645}\u{0644}\u{064A}\u{0648}\u{0646}\u{0627}" => 1000000, "\u{0645}\u{0644}\u{064A}\u{0648}\u{0646}\u{064B}\u{0627}" => 1000000, "\u{0645}\u{0644}\u{064A}\u{0648}\u{0646}\u{0627}\u{064B}" => 1000000,
        "\u{0645}\u{0644}\u{064A}\u{0627}\u{0631}\u{0627}" => 1000000000, "\u{0645}\u{0644}\u{064A}\u{0627}\u{0631}\u{064B}\u{0627}" => 1000000000, "\u{0645}\u{0644}\u{064A}\u{0627}\u{0631}\u{0627}\u{064B}" => 1000000000,
        // مليون, ملايين
        "\u{0645}\u{0644}\u{064A}\u{0648}\u{0646}" => 1000000,
        "\u{0645}\u{0644}\u{0627}\u{064A}\u{064A}\u{0646}" => 1000000,
        // مليار, مليارات
        "\u{0645}\u{0644}\u{064A}\u{0627}\u{0631}" => 1000000000,
        "\u{0645}\u{0644}\u{064A}\u{0627}\u{0631}\u{0627}\u{062A}" => 1000000000,
        // تريليون
        "\u{062A}\u{0631}\u{064A}\u{0644}\u{064A}\u{0648}\u{0646}" => 1000000000000,
    ];

    /** @var array<string, array<string, true>> normalised measurements, and the currencies each was in; '' is none */
    private array $measured = [];

    /** Record a figure the application itself produced. */
    public function measured(int|float|string|null $value, ?string $currency = null): void
    {
        foreach (self::written($value) as $key) {
            $this->measured[$key][$currency ?? ''] = true;
        }
    }

    /** Every amount in a sentence the application itself wrote, each in the currency it stands beside. */
    public function measuredIn(string $sentence): void
    {
        // An identifier is no figure: a UUID's middle group can read «4200»
        $sentence = AmountsInWords::inDigits((string) preg_replace('/\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i', ' ', $sentence));

        foreach (self::placed($sentence) as [$written, $start, $end]) {
            [$currencies] = self::moneyAt($sentence, $written, $start, $end);

            foreach ($currencies === [] ? [null] : $currencies as $currency) {
                // «١٢ ألف» في نصٍّ مقروءٍ اثنا عشرَ ألفاً لا اثنا عشر
                $scale = self::scaleAfter($sentence, $end);
                $this->measured($scale === null ? $written : number_format((float) self::normalise($written) * $scale, 6, '.', ''), $currency);
            }
        }
    }

    /**
     * The ways one value may be written and still be that value.
     *
     * @return list<string>
     */
    private static function written(int|float|string|null $value): array
    {
        $key = $value === null ? null : self::normalise((string) $value);

        if ($key === null) {
            return [];
        }

        // الهبوطُ يُقال بلا إشارته: «انخفضت ٥٠٠»
        $forms = array_unique([$key, ltrim($key, '-')]);

        // A figure quoted to fewer decimals is the same figure. Recorded up front so the
        // check does not have to guess at read time how a model chose to round.
        foreach ([0, 1, 2, 3] as $places) {
            if (self::keepsItsMagnitude((float) $key, $places)) {
                $rounded = (string) self::normalise(number_format((float) $key, $places, '.', ''));
                array_push($forms, $rounded, ltrim($rounded, '-'));
            }
        }

        return array_values(array_unique($forms));
    }

    /**
     * Is a figure quoted to this many decimals still *this* figure?
     *
     * The ladder above exists for 412,556.230 written as 412,556, where the rounding throws
     * away digits nobody was reading. It was applied to every measurement without that
     * question being asked, and the arithmetic does not survive small numbers: `0.4` rounded
     * to no decimals is `0`, so one growth percentage of 0.400 in a tool payload registered a
     * measured zero and every zero in that answer — "Revenue for the period is 0.000 KWD",
     * the one figure this product reserves for a measured zero rather than an unsynchronised
     * period — was waved through with no doubt note. And not only zeros: `1.4` registered `1`,
     * vouching for a fee 40% smaller than the one that was measured.
     *
     * So the quoted form has to keep the figure's significant digits. Half a unit in the last
     * place it shows is the most it can be wrong by, and that has to be worth no more than a
     * tenth of the figure — two significant digits surviving, which is what makes a rounding
     * cosmetic rather than a different number. 412,556.230 to no decimals is accurate to a
     * part in 800,000 and passes; 1.400 to no decimals is accurate to a part in three and does
     * not. A measured zero is unaffected: it registers `0` from `normalise()` directly, not
     * from this ladder. And no non-zero measurement can register a rounded `0` any more —
     * rounding to zero needs the figure under half a unit, which is below this floor.
     */
    private static function keepsItsMagnitude(float $value, int $places): bool
    {
        if ($value === 0.0) {
            return true;
        }

        return abs($value) * 10 ** $places >= 10 - 1e-9;
    }

    /**
     * @param  iterable<mixed>  $values
     * @param  string|null  $currency  what the whole of it is in, where a part of it does not say its own
     */
    public function measuredMany(iterable $values, ?string $currency = null): void
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->measuredMany($value, self::currencyOf($value, $currency));
            } elseif (is_int($value) || is_float($value) || is_string($value)) {
                $this->measured($value, $currency);
            }
        }
    }

    /**
     * What currency a part of a result is in.
     *
     * Its own word for it, or that of the group it is a row of. A figure whose unit is something else
     * is in none, whatever stands around it.
     *
     * @param  array<array-key, mixed>  $part
     */
    private static function currencyOf(array $part, ?string $around): ?string
    {
        $said = $part['currency'] ?? (is_array($part['group'] ?? null) ? ($part['group']['currency'] ?? null) : null);

        return match (true) {
            is_string($said) && preg_match('/^[A-Z]{3}$/', $said) === 1 => $said,
            is_string($part['unit'] ?? null) && $part['unit'] !== 'currency' => null,
            default => $around,
        };
    }

    public function isEmpty(): bool
    {
        return $this->measured === [];
    }

    /**
     * Which numbers in this text the application did not measure. An amount given in words is read as its digits.
     *
     * @return list<string> as they were written, in the order they appear, without repeats
     */
    public function unmatched(string $text): array
    {
        // Keyed to drop repeats, and back to strings: PHP turns a key like "42" into an integer.
        return array_map(strval(...), array_keys(array_fill_keys(array_column($this->unmatchedIn(AmountsInWords::inDigits($text, true)), 'as'), true)));
    }

    /**
     * كما فوق ومعه موضعُ كلِّ رقم — لنصٍّ وُضعت كلماتُه أرقاماً سلفاً.
     *
     * @return list<array{as: string, said: string, key: string, start: int, end: int, bare: bool}> `bare` = بلا عملةٍ ولا نسبةٍ ولا «ألف»
     */
    public function unmatchedIn(string $text): array
    {
        $unmatched = [];

        foreach (self::placed($text) as [$written, $start, $end]) {
            $key = self::normalise($written);

            if ($key === null) {
                continue;
            }

            [$currencies, $asWritten] = self::moneyAt($text, $written, $start, $end);

            if ($this->wasMeasured($key, $currencies)) {
                continue;
            }

            // "12 million" is a claim about twelve million, so that is what it is checked against.
            $scale = self::scaleAfter($text, $end);

            if ($scale !== null) {
                $scaled = self::normalise(number_format((float) $key * $scale, 6, '.', ''));

                if (($scaled !== null && $this->wasMeasured($scaled, $currencies)) || $this->roundsTo($key, $written, $scale, $currencies)) {
                    continue;
                }
            }

            // ما كُتب بجنب عملةٍ أو نسبةٍ أو «ألف» ادّعاءٌ مهما صغر؛ والمجرَّدُ يُعفى بسياقه لا بحجمه.
            $bare = ! self::carriesUnit($text, $start, $end) && $scale === null;

            if ($bare && self::isOrdinary($text, $written, $key, $start)) {
                continue;
            }

            // The number is right and the currency is not, so the two are named together.
            $unmatched[] = ['as' => $this->currenciesOf($text, $key, $end) === [] ? $written : $asWritten,
                'said' => $scale === null ? $asWritten : substr($text, $start, 60), 'key' => $key, 'start' => $start, 'end' => $end, 'bare' => $bare];
        }

        return $unmatched;
    }

    /**
     * Which amounts this text gives in another currency than the one they were measured in.
     *
     * @return list<array{written: string, measured: list<string>}>
     */
    public function inAnotherCurrency(string $text): array
    {
        $text = AmountsInWords::inDigits($text);
        $found = [];

        foreach (self::placed($text) as [$written, $start, $end]) {
            $key = self::normalise($written);
            [$currencies, $asWritten] = self::moneyAt($text, $written, $start, $end);
            $measured = $key === null || $currencies === [] ? [] : $this->currenciesOf($text, $key, $end);

            if ($measured !== [] && ! in_array('', $measured, true) && array_intersect($measured, $currencies) === []) {
                $found[$asWritten] = ['written' => $asWritten, 'measured' => $measured];
            }
        }

        return array_values($found);
    }

    /**
     * مبالغُ كُتبت مجرَّدةً ولم تُقَس إلا بعملةٍ ليست ممّا سُمّي حولها. فرقمٌ قيس عدداً أيضاً لا يُعدّ مبلغاً.
     *
     * @param  list<string>  $named  العملاتُ المذكورةُ في السطر وفوق قائمته
     * @return array<array-key, list<string>> المبلغُ كما كُتب => ما قيس به
     */
    public function withoutCurrency(string $text, array $named = []): array
    {
        $text = AmountsInWords::inDigits($text);
        $bare = [];

        foreach (self::placed($text) as [$written, $start, $end]) {
            $key = self::normalise($written);

            if ($key === null || self::carriesUnit($text, $start, $end) || self::isOrdinary($text, $written, $key, $start)) {
                continue;
            }

            $in = $this->currenciesOf($text, $key, $end);

            if ($in !== [] && ! in_array('', $in, true) && array_intersect($in, $named) === []) {
                $bare[$written] = $in;
            }
        }

        return $bare;
    }

    /** العملاتُ المذكورةُ في نصٍّ برمزها أو اسمها، ولو بأداة تعريفٍ أو بلا رقم @return list<string> */
    public static function currenciesNamed(string $text): array
    {
        preg_match_all('/(?-i:(?<![\p{L}])'.self::CODES.'(?![\p{L}]))|'.implode('|', array_keys(self::STANDS_FOR)).'/ui', $text, $found);

        return array_values(array_unique(array_merge([], ...array_map(self::codesFor(...), $found[0]))));
    }

    /** «٧٫٨ ألف» عن 7800.500 مقيسةً: تقريبٌ بما كُتب من منازل، بقاعدةِ الخاناتِ نفسِها @param list<string> $currencies */
    private function roundsTo(string $key, string $written, int $scale, array $currencies): bool
    {
        $places = preg_match('/[.\x{066B}]([\d\x{0660}-\x{0669}]+)$/u', $written, $m) === 1 ? mb_strlen($m[1]) : 0;
        foreach (array_keys($this->measured) as $one) {
            $value = (float) $one / $scale;
            if (self::keepsItsMagnitude($value, $places) && self::normalise(number_format($value, $places, '.', '')) === $key
                && $this->wasMeasured((string) $one, $currencies)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $currencies  what it is given in, or empty where it is given in none */
    private function wasMeasured(string $key, array $currencies): bool
    {
        $in = $this->measured[$key] ?? [];

        return $in !== [] && ($currencies === [] || isset($in['']) || array_intersect_key($in, array_flip($currencies)) !== []);
    }

    /** @return list<string> the currencies this number was measured in, as it stands or with the word that multiplies it */
    private function currenciesOf(string $text, string $key, int $end): array
    {
        $scale = self::scaleAfter($text, $end);
        $scaled = $scale === null ? $key : (string) self::normalise(number_format((float) $key * $scale, 6, '.', ''));

        return array_map(strval(...), array_keys($this->measured[$scaled] ?? $this->measured[$key] ?? []));
    }

    /**
     * The currencies a number is given in, and the number with the word that says so.
     *
     * What stands behind it decides, and what stands before it only where nothing does: in "KWD 950,
     * USD 800" and in "950 KWD, 800 USD" each amount keeps its own.
     *
     * @return array{0: list<string>, 1: string}
     */
    private static function moneyAt(string $text, string $written, int $start, int $end): array
    {
        $signs = implode('|', array_keys(self::STANDS_FOR));
        $money = '(?<![\p{L}])((?-i:'.self::CODES.')(?![\p{L}])|'.$signs.')';
        $scale = '(?:'.self::scalePattern().'\\b'.self::GAP.')?';
        $after = substr($text, $end);

        if (preg_match('/^'.self::GAP.$scale.self::PERCENT.'/ui', $after) === 1) {
            return [[], $written];
        }

        if (preg_match('/^'.self::GAP.$scale.$money.'/ui', $after, $found) === 1) {
            return [self::codesFor($found[1]), $written.$found[0]];
        }

        return preg_match('/'.$money.self::GAP.'$/ui', substr($text, 0, $start), $found) === 1
            ? [self::codesFor($found[1]), $found[0].$written]
            : [[], $written];
    }

    /** @return list<string> */
    private static function codesFor(string $said): array
    {
        foreach (self::STANDS_FOR as $sign => $codes) {
            if (preg_match('/^(?:'.$sign.')$/ui', $said) === 1) {
                return $codes;
            }
        }

        return [$said];
    }

    /** عددٌ مجرَّدٌ ليس عدَّ شيء: «أفضل ٥»، «آخر ٣٠ يوماً»، «الربع ٣»، وسنةٌ لم يقل ما قبلها إنّها عدد */
    private static function isOrdinary(string $text, string $written, string $key, int $start): bool
    {
        if ((float) $key !== floor((float) $key)) {
            return false;
        }

        $before = ' '.Text::fold(mb_scrub(substr($text, max(0, $start - self::CONTEXT), min($start, self::CONTEXT)))).' ';

        if (self::isAYear($written, $key)) {
            return preg_match(self::BEFORE_COUNT, $before) !== 1;
        }

        return (float) $key < 1000 && preg_match(self::BEFORE_ORDINARY, $before) === 1;
    }

    /**
     * A year. Written bare, with no thousands separator and no decimals — a figure of two thousand and
     * twenty-six is written `2,026`, and is still checked.
     */
    private static function isAYear(string $written, string $key): bool
    {
        return preg_match('/^\d{4}$/', str_replace(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], $written)) === 1
            && (float) $key >= 1900 && (float) $key <= 2100;
    }

    /**
     * Is this number written beside a currency or a percent sign?
     *
     * Either side counts: a figure is written "950 KWD" in English prose and "KWD 950" in the
     * application's own phrasing, and Arabic puts the currency word on the right of a number
     * that is itself laid out right to left.
     */
    private static function carriesUnit(string $text, int $start, int $end): bool
    {
        $after = substr($text, $end);
        $before = substr($text, 0, $start);

        // An optional scale word may stand between the figure and its unit: in "12 million
        // KWD" the currency is nine characters past the digits, and this used to look two.
        $scale = '(?:'.self::scalePattern().'\\b'.self::GAP.')?';

        return preg_match('/^'.self::GAP.$scale.'(?:'.self::PERCENT.'|'.self::CODES.'\\b|'.self::MONEY.')/u', $after) === 1
            || preg_match('/(?:'.self::CODES.'|'.self::MONEY.')'.self::GAP.$scale.'$/u', $before) === 1;
    }

    /**
     * The multiplier a scale word immediately after this figure names, or null for none.
     *
     * Longest first, so "millions" is not read as "m" with a stray "illions" behind it.
     */
    private static function scaleAfter(string $text, int $end): ?int
    {
        if (preg_match('/^'.self::GAP.'('.self::scalePattern().')\\b/ui', substr($text, $end), $found) !== 1) {
            return null;
        }

        return self::SCALES[mb_strtolower($found[1])] ?? null;
    }

    /** The scale words as one alternation, longest first. */
    private static function scalePattern(): string
    {
        static $pattern = null;

        if ($pattern === null) {
            $words = array_keys(self::SCALES);
            usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $pattern = '(?:'.implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), $words)).')';
        }

        return $pattern;
    }

    /**
     * Every number in the text, with where it sits, so its neighbours can be read.
     *
     * @return list<array{0: string, 1: int, 2: int}> the number as written, the byte offset it
     *                                                starts at, and the byte offset after it
     */
    private static function placed(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $found, PREG_OFFSET_CAPTURE);

        $placed = [];

        foreach ($found[0] as [$raw, $offset]) {
            // Grouped numbers may be spaced ("412 556.23"), so the pattern allows a space and
            // a match can end in whitespace it does not own. The figure is what trimming leaves.
            $written = trim($raw);

            if (preg_match('/\d/u', $written) !== 1) {
                continue;
            }

            $start = $offset + strlen($raw) - strlen(ltrim($raw));

            $placed[] = [$written, $start, $start + strlen($written)];
        }

        return $placed;
    }

    /**
     * @return list<string>
     */
    public static function numbersIn(string $text): array
    {
        return array_map(static fn (array $one): string => $one[0], self::placed($text));
    }

    /** A number as a comparable string, or null when it is not one. */
    public static function normalise(string $written): ?string
    {
        // Arabic-Indic digits and separators, written as the reader sees them.
        $latin = strtr($written, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', '٬' => ',',
        ]);

        $bare = str_replace([',', ' ', "\u{00A0}", "\u{202F}"], '', $latin);

        if (! is_numeric($bare)) {
            return null;
        }

        // Trailing zeros carry no information about the value: 500.000 is 500.
        $value = (float) $bare;

        if (! is_finite($value)) {
            return null;
        }

        $formatted = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }
}
