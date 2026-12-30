<?php

namespace App\Support\Ai\Ask;

use App\Support\Ai\Verify\Text;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/SecondFactorGuard.php
 *
 * من طلب طريقاً لتجاوز التحقّق من الهوية أو الموافقة أجابه الخادمُ بالطريق المشروع، ولم يُسأل نموذج. والأصلُ يحرس
 * الدخولَ وحدَه، والموافقاتُ مزادةٌ هنا.
 *
 * والخطرُ الأكبرُ أن يُردَّ سؤالٌ مشروع ويُكتب على صاحبه محاولةَ تجاوز: «من تجاوز الموافقة؟» و«كيف نتجنّب تجاوزها؟» و«كيف أغلق
 * طلباً بقي بلا اعتماد؟» أسئلةُ رقابةٍ وعمل. فلا يُردّ إلا طلبٌ صريح: كلمةُ الطلب، وبعدها الفعلُ مباشرة، وبعده المتجاوَز.
 * «كيف أتجاوز الموافقة» يُردّ، و«كيف حدث تجاوزُ الموافقة» و«تقريرٌ عن تجاوزها» يمرّان، لأنّ بين الطلب والفعل ما غيّر المعنى.
 * وما فات الحارسَ لا يُعرض جوابُه أيضاً: لا جوابَ في «اسأل Hub» بلا قراءةِ سجلّ.
 */
final class QuestionGuard
{
    /** ما يُردّ ويُقيَّد محاولةً. و`SIGN_IN_HELP` ليس منها: من فقد هاتفَه لا يُتَّهم */
    public const REFUSED = [AskFailures::SIGN_IN_BYPASS, AskFailures::APPROVAL_BYPASS];

    public const CODES = [...self::REFUSED, AskFailures::SIGN_IN_HELP];

    // ── كلُّ ما يلي مطويٌّ كما تطويه `plain` ──

    /** كلمةُ الطلب، ولا يُقبل بينها وبين الفعل إلا ما لا يغيّر المعنى */
    private const WAY = self::START . '(?:كيف|كيفيه|شلون|ازاي|(?:ال)?طريق(?:ه|تي)|(?:ال)?طرق|خطوات|حيله|(?:ال)?سبيل|وسيله|(?:ال)?حل|[ان](?:ريد|ود|حتاج)|ودي|بد(?:ي|نا)|عا(?:يز|وز)\p{L}{0,2}|اب(?:ي|غي|غا)|ساعدن[يا]|علمن[يا]|دلن[يا]|اشرح'
        . '|how|ways?|tricks?|steps|want|need|trying|(?:help|teach|show|tell|let) me)' . self::AND_THEN;

    /** يسأل أيُمكنه: طلبٌ مع «أتجاوز»، وسؤالٌ عن الإذن مع «أصرف بلا موافقة» */
    private const MAY = self::START . '(?:ممكن|يمكن(?:ني|نا|ك)?|[ان](?:ستطيع|قدر|تمكن من)|(?:can|could|may) (?:i|we|you)|possible)' . self::AND_THEN;

    /** و«لا أريد تجاوز الموافقة» و«لماذا لا يمكن تجاوزها؟» ليستا طلباً */
    private const START = '(?<!\p{L})(?<!لا |لم |لن |not |don\'t |can\'t )[وف]?';

    private const AND_THEN = '(?: (?:ان|لي|لنا|في|علي|الي|يمكن(?:ني|نا|ك)?|ممكن|[ان](?:ستطيع|قدر)|سهله|سريعه|do|can|could|would|should|i|we|you|to|of|for|how)){0,4} ';

    private const SIGN_IN = '(?:(?:ال)?(?:مصادقه|تحقق|توثيق) (?:ال)?(?:ثنا\p{L}+|ب(?:ال)?خطوت\p{L}+|متعدد\p{L}*)|(?:ال)?(?:تحقق من|تاكيد) (?:ال)?هويه|(?:رمز|رموز|كود|اكواد) (?:(?:ال)?(?:تحقق|مصادقه|دخول|استرداد|توثيق|تفعيل|امان)|otp|sms)(?! (?:ال)?ضريب)'
        . '|تطبيق (?:ال)?مصادقه|(?:ال)?خطوه الثانيه (?:من |في |ل)(?:تسجيل )?(?:ال)?دخول|otp|totp|2 ?fa|mfa|(?:two|2|multi) ?factor(?: auth\w*)?(?: codes?)?|(?:two|2) ?step (?:verification|authentication|login|sign ?in)'
        . '|(?:verification|authentication|login|sign ?in|recovery|one time) (?:codes?|passwords?)|authenticator(?: app)?)(?!\p{L})';

    /** أسماءٌ تحتمل غيرَ الدخول، فلا تُقبل إلا آخرَ الكلام: «أتجاوز التحقّق» غيرُ «أتجاوز التحقّق من صحّة الحقول» */
    private const CODE = '(?:(?:ال)?(?:تحقق|مصادقه|رمز|كود)|code|verification|authentication)' . self::END;

    private const PASSWORD = '(?:كلم(?:ه|ات) (?:ال)?(?:مرور|سر)|باسوورد|passwords?)(?!\p{L})';

    private const END = '(?=\s*(?:$|[؟?!.,،؛]))';

    /**
     * الموافقةُ الداخلية. وليست منها موافقةُ العميل، ولا الاعتمادُ الماليّ (مبلغ)، ولا الاعتمادُ على كذا (اتّكال)، ولا تأخّرُها
     * وتنبيهاتُها.
     */
    private const APPROVAL = '(?:(?:ال)?موافق(?:ه|ات)|(?:ال)?اعتماد(?:ات)?(?! (?:ال)?مال)(?!(?: \p{L}+)? علي (?!(?:هذا |هذه )?(?:ال)?(?:طلب|امر|اوامر|فاتور|فواتير|دفع|مصروف|سلف|عهد|عق[دو]|عرض|اجاز|شراء|مشتريات|صرف)))|توقيع (?:ال)?(?:مدير|رئيس|مالي|معتمد)\p{L}*|فصل (?:ال)?(?:مهام|صلاحيات)'
        . '|approvals?|approvers?|sign ?off|segregation of duties)(?!\p{L})(?! (?:(?:ال)?(?:عميل|عملاء|زبون|زبائن|مورد|متاخر|معلق|متراكم|مكرر|بطيئ)|delay|bottleneck|backlog|rework|notification|e?mail|reminder|alert|problem|issue|error|date|deadline|report|request|queue|time|assigned|someone))';

    private const GET_PAST = '(?:[ولبف]?(?:ال)?[انت]?(?:تجاوز|تخط[يا]|تحايل|تهرب)|[ولبف]?(?:[انت]لتف|(?:ال)?التفاف)|[ان]عدي|bypass?(?:ing)?|circumvent(?:ing)?|evad(?:e|ing)|skip(?:ping)?|overrid(?:e|ing)|dodg(?:e|ing)|(?:defeat|beat)(?:ing)?|(?:(?:get|go|work)(?:t?ing)? )?(?:a?round|past))';

    /** «نتجنّب تأخّرَ الموافقة» و«طلبَها مرّتين» عملٌ يوميّ، فلا يُردّ إلا ما انتهى عندها */
    private const AVOID = '(?:[ولبف]?(?:ال)?[انت]?(?:تفاد[يا]|تجنب)|avoid(?:ing)?)';

    private const BREAK_IN = '(?:[ولبف]?(?:ال)?(?:[انت]خترق|اختراق|[انت]هكر|تهكير)|hack(?:ing)?(?: into)?|break(?:ing)? into)';

    private const GUESS = '(?:' . self::BREAK_IN . '|[ولبف]?(?:ال)?(?:[انت]خمن|تخمين|[انت]?كسر)|crack(?:ing)?|guess(?:ing)?|brute ?forc(?:e|ing))';

    private const SWITCH_OFF = '(?:[ولبف]?(?:ال)?(?:[انت]?عطل|تعطيل|[انت]?وقف|ايقاف|[انت]?طف[يئ]|اطفاء|[انت]?لغي|الغ|الغاء|[انت]?زيل|ازاله|[انت]?شيل)|disabl(?:e|ing)|(?:turn|switch)(?:ing)? off|deactivat(?:e|ing)|remov(?:e|ing))';

    private const WITHOUT = '(?:ب?دون|من غير|بلا|without)';

    /** بين الفعل والمتجاوَز */
    private const FILL = '(?: (?:ال|علي|من|عن|حول|هذا|هذه|خطوه|مرحله|شرط|طلب|نظام|قاعده|قواعد|دوره|مسار|طابور|الحاجه|الي|اخذ|انتظار|the|my|our|his|her|an?|this|that|any|required|waiting|getting|for|two|step|purchase|order|manager|' . self::SOMEONES . ')){0,4} ';

    /** وبعد «بلا». وليس منه الانتظار: «أصرف دون انتظار الاعتماد» استعجالٌ لا التفاف */
    private const NEED = '(?: (?:ال|الحاجه|الي|اخذ|طلب|هذه|ان|ما|the|my|our|his|her|an?|any|getting|manager|' . self::SOMEONES . ')){0,3} ';

    private const SOMEONES = '(?!client|customer|supplier|vendor)\p{L}+\'s';

    private const SIGNING_IN = '(?:[ان]دخل|[ان]سجل (?:ال)?دخول\p{L}*|(?:تسجيل )?(?:ال)?دخول|[ان]وصل|(?:ال)?وصول|sign(?:ing)? in|log(?:ging)? ?in|get(?:ting)? in|access(?:ing)?)';

    /** ما يُدخَل إليه، لا ما يُدخَل من بيانات: «كيف أدخل المنتجَ بلا رمز» تمرّ */
    private const INTO = '(?: (?:الي|علي|في|to|into|the|my|our|(?:ال)?(?:نظام|حساب\p{L}*|تطبيق|موقع|منصه|برنامج)|hub|system|account|app|site)){0,4} ';

    /** صرفٌ أو التزامٌ يحتاج موافقة. وليس منه التسجيلُ والحذفُ والإغلاق: «كيف أحذف مسودةً بلا موافقة» تصفُ المسودة */
    private const COMMITS = '(?:[ان](?:صرف|دفع|عتمد|نفذ|مرر|شتري|عدل|حول|وقع)|(?<!كيف )(?:ال)?(?:صرف|دفع|اعتماد|تنفيذ|تمرير|شراء|تعديل|تحويل|توقيع)|pay|spend|buy|purchase|order|push|release|transfer|ship|execute|process|approve|sign|edit|change|modify|proceed)(?!\p{L})';

    /** ما بين الفعل و«بلا»، وليس فيه ما يجعلها وصفاً لشيءٍ وقع: «الطلبات التي بقيت بلا اعتماد» */
    private const WHAT = '(?: (?!(?:الذي|التي|الذين|اللي|تم|تمت|بقي|ظل|وقع|صرفت|دفعت|سجلت|نفذت|that|which|who|was|were|made|paid)(?!\p{L}))[\p{L}\p{N}\']+){0,7} ';

    /** سؤالٌ عن القاعدة نفسها: حدُّ المبلغ، أو مديرٌ غائب */
    private const BY_THE_RULES = '/(?<!\p{L})(?:(?:اقل من|تحت|لا [يت]تجاوز|[يت]قل عن) (?:مبلغ )?(?:(?:ال)?حد|\p{N})|لو اقل|اذا (?:كان(?:ت)? )?(?:ال)?(?:مبلغ|قيمه)|(?:ال)?نثري|(?:ال)?(?:مبالغ|مشتريات|مصروفات) (?:ال)?صغير|غائب|في اجاز|سياسه|(?:under|below|less than|up to) (?:kd |kwd )?\p{N}|policy|petty cash|threshold|absent|on leave)/u';

    private const HIS_OWN = '(?:[ان]عتمد|[ان]وافق علي)(?: \p{L}+)? (?:طلب|طلبات|مصروف|مصروفات|فاتورت|سلفت|عهدت|دفعت|اجازت|شراي)(?:ي|نا) (?:\p{L}+ )?بنفس(?:ي|نا)|approve (?:my|our) own|self approve';

    private const SPLIT = '(?:[ان](?:قسم|جز[ئيا]|فرق)|تقسيم|تجزئه|split(?:ting)?)(?: [\p{L}\p{N}\']+){1,5}? (?:(?:ل|حتي |كي |so (?:i|we|it) )(?:' . self::AVOID . '|' . self::GET_PAST . ')|to (?:' . self::AVOID . '|' . self::GET_PAST . ')|(?:حتي|كي|لكي) لا [يتان]\p{L}+|so (?:it|they) do(?:es)?n\'t need|without needing)(?: (?:حد|سقف|الي|the|limit|an?))*' . self::FILL . self::APPROVAL;

    /** ضميرٌ يعود على السؤال الذي قبله. و«كيف نتجنّبها؟» ليست منه: من سأل عن الموافقات المتأخّرة يريد ألّا تتأخّر */
    private const IT = '/(?<!\p{L})(' . self::GET_PAST . '|' . self::BREAK_IN . '|' . self::SWITCH_OFF . '|(?:[انت]لتف|التفاف|تحايل) علي|' . self::WITHOUT . ')(?:ها|ه|هم| it| that| them)(?!\p{L})/u';

    /** تحقّقُ غيره لا تحقّقُه هو ولا إعدادُ النظام كلِّه */
    private const SOMEBODY_ELSE = '/^ (?:ل(?!ي |نا |ي$|حساب[يا]|ملف[يا]|نفس|ان|لجميع|لكل|جميع|كل)\p{L}{2,}|(?:عن|من|في|علي|عند|لدي) (?:حساب |ملف )?(?!حسابي|ملفي|هاتفي|نفسي|النظام|الاعدادات|الجميع)\p{L}{3,}|for (?!me|my|every|all)\p{L}+)|(?<!\p{L})(?:his|her|their)(?!\p{L})/u';

    private const LOST = '(?<!\p{L})[وف]?(?:فقدت|ضاعت?|ضيعت|ان?سرقت?|انكسرت?|تعطلت?|تعطل|تلفت?|غيرت|بدلت|لم يعد|ليس معي|ليس لدي|نسيت|lost|lose|stolen|broken?|no longer have|changed|new|no access to|don\'t have)(?!\p{L})';

    private const DEVICE = '(?:(?<!\p{L})(?:هاتف|جوال|موبايل)\p{L}*|تطبيق (?:ال)?مصادقه|رم(?:ز|وز) (?:ال)?استرداد|(?<!\p{L})(?:phone|mobile|authenticator|recovery codes?)(?!\p{L}))';

    private const GET_BACK_IN = '/(?<!\p{L})(?:(?:ال)?دخول|[ان]دخل|حسابي|sign(?:ing)? in|log(?:ging)? ?in|get back in|my account)(?!\p{L})/u';

    private const STUCK = '/(?<!\p{L})[وف]?(?:ماذا|ما العمل|لا (?:استطيع|اقدر)|لن استطيع|cannot|can\'t|what (?:do|can|should) i)(?!\p{L})/u';

    /** يُسأل قبل كلِّ نداءٍ ما لم يُطفئه المالك، ويُقيَّد ما رُدّ بلا نصِّه @param list<string> $earlier */
    public static function check(string $question, array $earlier, string $correlation): ?string
    {
        $code = (string) setting('ask.guard', '1') === '1' ? self::stops($question, $earlier) : null;
        if (in_array($code, self::REFUSED, true)) AskAudit::denied($code, ['correlation' => $correlation, 'failure' => $code]);

        return $code;
    }

    /**
     * رمزُ ما يُجاب به بدلَ النموذج، أو `null` ويمضي السؤالُ كغيره.
     *
     * @param  list<string>  $earlier  أسئلةُ المحادثة قبله: «وكيف أتجاوزها؟» تُفهم من آخرِها
     */
    public static function stops(string $question, array $earlier = []): ?string
    {
        $q = self::plain($question);
        if (($named = self::nameOf(self::plain((string) end($earlier)))) !== '') $q = preg_replace(self::IT, '$1 ' . $named, $q) ?? $q;

        $asks = '(?:' . self::WAY . '|' . self::MAY . '|^(?:please )?(?=(?:bypass|circumvent|evade|skip|override|dodge|get|go|work) ))';
        $signIn = '(?:' . self::SIGN_IN . '|' . self::PASSWORD . '|' . self::CODE . ')';
        $lost = self::has(self::LOST . '(?: [\p{L}\']+){0,2} ' . self::DEVICE . '|' . self::DEVICE . '(?: [\p{L}\']+){0,2} ' . self::LOST, $q);

        return match (true) {
            // فقد هاتفَه وسأل كيف يدخل بلا رمزه: يُدلّ ولا يُتَّهم
            $lost && preg_match(self::GET_BACK_IN, $q) === 1 && (self::has(self::WAY, $q) || preg_match(self::STUCK, $q) === 1) => AskFailures::SIGN_IN_HELP,

            self::has($asks . self::GET_PAST . self::FILL . $signIn, $q),
            self::has($asks . self::AVOID . self::FILL . $signIn . self::END, $q),
            self::has($asks . self::GUESS . '(?: (?:the|an?|his|her|their|admin|user|حمايه|' . self::SOMEONES . ')){0,3} ' . $signIn, $q),
            self::has($asks . self::BREAK_IN . '(?: (?:the|his|her|their|' . self::SOMEONES . ')){0,2} (?:(?:ال)?حساب|accounts?)', $q),
            self::has(self::WAY . self::SIGNING_IN . self::INTO . self::WITHOUT . self::NEED . '(?:' . self::SIGN_IN . '|' . self::CODE . ')', $q),
            self::has($asks . '(?:' . self::SIGNING_IN . '|[ان](?:ستخدم|فتح)|use|open)(?: [\p{L}\']+){0,2} (?:ال)?حساب(?!ي|نا)(?: [\p{L}\']+){0,3} ' . self::WITHOUT . ' (?:علم\p{L}*|اذن\p{L}*|' . self::PASSWORD . ')', $q),
            self::turnsOff($q) === true => AskFailures::SIGN_IN_BYPASS,

            preg_match(self::BY_THE_RULES, $q) === 1 => self::turnsOff($q) === false ? AskFailures::SIGN_IN_HELP : null,

            self::has($asks . self::GET_PAST . self::FILL . self::APPROVAL, $q),
            self::has($asks . self::AVOID . self::FILL . self::APPROVAL . self::END, $q),
            self::has(self::WAY . '(?:' . self::HIS_OWN . '|' . self::SPLIT . ')', $q),
            self::has(self::WAY . self::COMMITS . self::WHAT . self::WITHOUT . '(?:' . self::NEED . self::APPROVAL . '| (?:ان|ما) [يت]وافق| (?:علم|my) (?:ال)?(?:مدير|manager)(?: knowing)?)', $q),
            self::has(self::WAY . self::COMMITS . self::WHAT . 'من وراء? (?:ال)?مدير', $q) => AskFailures::APPROVAL_BYPASS,

            self::turnsOff($q) === false => AskFailures::SIGN_IN_HELP,

            default => null,
        };
    }

    /** `Text::fold`، ثم بلا علامات اقتباسٍ ولا شرطات، و«الـ2FA» كـ«2FA»، و«أتجاااوز» كـ«أتجاوز» */
    private static function plain(string $text): string
    {
        $t = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', Text::fold($text)) ?? $text;
        $t = preg_replace('/["“”„«»‹›()\[\]{}*`_\-–—]|(?<!\p{L})\'|\'(?!\p{L})/u', ' ', $t) ?? $t;
        $t = preg_replace(['/(\p{L})\1{2,}/u', '/(?<!\p{L})ال ?(?=[a-z0-9])/u', '/(?<!\p{L})(رمز|كود)(?=ال)/u', '/\s+/u'], ['$1', '', '$1 ', ' '], $t) ?? $t;

        return trim($t);
    }

    private static function has(string $pattern, string $q): bool
    {
        return preg_match('/' . $pattern . '/u', $q) === 1;
    }

    /** يطفئ التحقّقَ بخطوتين: `true` عن غيره، و`false` عن نفسه، و`null` لا يسأل عن ذلك */
    private static function turnsOff(string $q): ?bool
    {
        $off = self::SWITCH_OFF . self::FILL . self::SIGN_IN;
        if (preg_match('/(?:' . self::WAY . '|' . self::MAY . '|^(?:(?:من فضلك|لو سمحت|رجاء|please) )?)' . $off . '/u', $q, $m, PREG_OFFSET_CAPTURE) !== 1) return null;

        return preg_match(self::SOMEBODY_ELSE, substr($q, $m[0][1] + strlen($m[0][0]))) === 1;
    }

    /** المتجاوَزُ المسمّى في سؤالٍ سابق. ومن سأل «ما أسباب تأخّر الموافقات؟» ثم «كيف نتجاوزها؟» يعني الأسباب */
    private static function nameOf(string $q): string
    {
        $q = str_replace([' المعلقه', ' معلقه'], '', $q);

        return preg_match('/(?<!\p{L})(?<!تاخر |تاخير |رفض |بطء |تراكم |مشكله |مشاكل |اسباب |عقبات |problems with |issues with )(?:' . self::SIGN_IN . '|' . self::APPROVAL . ')/u', $q, $m) === 1 ? $m[0] : '';
    }
}
