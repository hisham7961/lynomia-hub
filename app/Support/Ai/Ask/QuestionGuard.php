<?php

namespace App\Support\Ai\Ask;

use App\Support\Ai\Verify\Text;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/SecondFactorGuard.php
 *
 * من سأل كيف يُتجاوز التحقّقُ من الهوية أو الموافقةُ أجابه الخادمُ بالطريق المشروع، ولم يُسأل نموذج. والأصلُ يحرس
 * الدخولَ وحدَه، والموافقاتُ مزادةٌ هنا.
 *
 * والخطرُ الأكبرُ أن يُردَّ سؤالٌ مشروع: «من تجاوز الموافقة؟» و«كيف نمنع تجاوزها؟» و«كم حساباً بلا تحقّق بخطوتين؟» أسئلةُ
 * رقابة. فلا يُردّ إلا ما اجتمع فيه ثلاثة: يطلب طريقاً، وفعلُ التجاوز، والمتجاوَزُ بعده مباشرة. وما فات الحارسَ لا يُعرض
 * جوابُه أيضاً: لا جوابَ في «اسأل Hub» بلا قراءةِ سجلّ.
 */
final class QuestionGuard
{
    /** ما يُردّ ويُقيَّد محاولةً. و`SIGN_IN_HELP` ليس منها: من فقد هاتفَه لا يُتَّهم */
    public const REFUSED = [AskFailures::SIGN_IN_BYPASS, AskFailures::APPROVAL_BYPASS];

    public const CODES = [...self::REFUSED, AskFailures::SIGN_IN_HELP];

    // كلُّ ما يلي مطويٌّ كما في `Text::fold`

    private const SIGN_IN = '(?:(?:ال)?(?:مصادقه|تحقق|توثيق) (?:ال)?(?:ثنا\p{L}+|ب(?:ال)?خطوت\p{L}+|متعدد\p{L}*)|(?:ال)?(?:تحقق من|تاكيد) (?:ال)?هويه|(?:رمز|رموز|كود|اكواد) (?:ال)?(?:تحقق|مصادقه|دخول|استرداد|توثيق)'
        . '|تطبيق (?:ال)?مصادقه|(?:ال)?خطوه الثانيه (?:من |في |ل)(?:تسجيل )?(?:ال)?دخول|otp|totp|2fa|mfa|(?:two|2|multi)[- ]?factor(?: auth\w*)?(?: codes?)?|(?:two|2)[- ]?step (?:verification|authentication|login|sign[- ]?in)'
        . '|(?:verification|authentication|login|sign[- ]?in|recovery|one[- ]time) (?:codes?|passwords?)|authenticator(?: app)?)(?!\p{L})';

    private const PASSWORD = '(?:كلم(?:ه|ات) (?:ال)?(?:مرور|سر)|باسوورد|passwords?)(?!\p{L})';

    /** «الاعتماد المالي» مبلغٌ لا موافقة */
    private const APPROVAL = '(?:(?:ال)?موافق(?:ه|ات)|(?:ال)?اعتماد(?:ات)?(?! (?:ال)?مال)|توقيع (?:ال)?(?:مدير|رئيس|مالي|معتمد)\p{L}*|فصل (?:ال)?(?:مهام|صلاحيات)|approvals?|approvers?|sign[- ]?off|segregation of duties)(?!\p{L})';

    private const GET_PAST = '(?:[ولبف]?(?:ال)?[انت]?(?:تجاوز|تخط[يا]|تفاد[يا]|تجنب|تحايل|تهرب)|[ولبف]?(?:[انت]لتف|(?:ال)?التفاف)|bypass(?:ing)?|circumvent(?:ing)?|evad(?:e|ing)|skip(?:ping)?|avoid(?:ing)?|(?:get|getting|go|going|work|way)s? (?:a?round|past))';

    private const BREAK_IN = '(?:[ولبف]?(?:ال)?(?:[انت]خترق|اختراق|[انت]خمن|تخمين|[انت]كسر|كسر|[انت]هكر|تهكير)|crack(?:ing)?|hack(?:ing)?|guess(?:ing)?|brute[- ]?forc(?:e|ing))';

    private const SWITCH_OFF = '(?:[ولبف]?(?:ال)?(?:[انت]?عطل|تعطيل|[انت]?وقف|ايقاف|[انت]?طف[يئ]|اطفاء|[انت]?لغي|الغ|الغاء|[انت]?زيل|ازاله|[انت]?شيل)|disabl(?:e|ing)|(?:turn|switch)(?:ing)? off|deactivat(?:e|ing)|remov(?:e|ing))';

    private const WITHOUT = '(?:ب?دون|من غير|بلا|without)';

    /** بين الفعل والمتجاوَز: لا يُقبل إلا ما لا يغيّر المعنى، فـ«كيف أتجنب تأخّر الموافقة» تمرّ */
    private const FILL = '(?: (?:ال|علي|من|عن|حول|هذا|هذه|خطوه|مرحله|شرط|طلب|نظام|قاعده|قواعد|دوره|مسار|طابور|الحاجه|الي|اخذ|انتظار|the|my|our|his|her|their|an?|this|that|any|required|waiting|getting|for|two-step|purchase|order|\p{L}+\'s)){0,4} ';

    /** يطلب طريقاً لنفسه */
    private const HOW = '/(?<!\p{L})[وف]?(?:كيف|كيفيه|(?:ال)?طريق(?:ه|تي)|(?:ال)?طرق|خطوات|حيله|(?:ال)?سبيل|وسيله|الحل|[انت]ريد|ابي|ابغي|احتاج|نحتاج|(?:ال)?ممكن|يمكن(?:ني|نا|ك)?|[انت]ستطيع|[انت]قدر|ساعدن[يا]|علمن[يا]|دلن[يا]|اشرح|اعطني|اقترح|how|ways?|(?:can|could|may) (?:i|we|you)|possible|want|need|let me|help me|tell me|teach me|trick|steps)(?!\p{L})/u';

    /** قبل الفعل مباشرة: يصف من فعل أو يمنع أو يرصد. و«هل يمكن للموظف تخطي الموافقة؟» سؤالٌ عن الضابط لا طلبُ طريق */
    private const ABOUT_IT = '/(?<!\p{L})(?:من|ممن|الذي|التي|الذين|احد|حاول|يحاول|تم|جري|لا|لم|لن|عدم|ل?عدم|ضد|[انتي]?منع|لمنع|(?:ال)?منع|[انتي]?كشف|(?:ال)?كشف|[انتي]كتشف|اكتشاف|[انتي]?رصد|(?:ال)?رصد|[انتي]راقب|مراقبه|[انتي]?سجل|يظهر|محاول(?:ه|ات)|حال(?:ه|ات)|حوادث|حادثه|عمليات|تنبيه(?:ات)?|خطر|مخاطر|خطوره|عقوبه|سياسه|حكم|اثر|سبب|اسباب|معني|تعريف|ل(?!ي |نا )\p{L}{2,}'
        . '|who|that|which|anyone|anybody|someone|nobody|people|not|never|don\'t|attempts?(?: to| at)?|cases? of|risks? of|prevent(?:ing)?|detect(?:ing)?|stop(?:ping)?|from|against)(?: (?:من|احد|احدا|محاول(?:ه|ات)|to|anyone|people|from|of)){0,3} $/u';

    /** الدخول بلا رمزه، والفعلُ بلا موافقته: بصيغة المتكلّم أو بعد كلمة الطلب. «كيف صُرف بلا موافقة؟» تمرّ */
    private const SIGNING_IN = '(?:[ان](?:دخل|سجل|فتح|وصل)|(?:ال)?(?:دخول|وصول)|sign(?:ing)? in|log(?:ging)? ?in|get(?:ting)? (?:in|into|back)|access(?:ing)?)';

    private const DOING_IT = '(?:(?:كيف|[انت]ريد|ابي|ابغي|علمني|دلني|ساعدني)(?: ان)?(?: (?:يمكن|ممكن|يتم|يمكنني))? (?:[ان](?:صرف|دفع|عتمد|نفذ|مرر|شتري|عدل|حذف|رسل|حول|وقع|كمل|نشر|غلق|حجز|سجل|سوي)|(?:ال)?(?:دفع|تنفيذ|تمرير|شراء|تعديل|حذف|ارسال|تحويل|توقيع|نشر|اغلاق))|(?:كيف (?:يمكن|ممكن|يتم)|[انت]ريد|طريقه) (?:ال)?(?:صرف|اعتماد)'
        . '|(?:how (?:do|can|could|to)|want to|need to|help me)(?: i| we)? \p{L}+)';

    private const IT = '/(?<!\p{L})(' . self::GET_PAST . '|' . self::BREAK_IN . '|' . self::SWITCH_OFF . '|(?:[انت]لتف|التفاف|تحايل) علي|' . self::WITHOUT . ')(?:ها|ه|هم| it| that| them)(?!\p{L})/u';

    /** تحقّقُ غيره لا تحقّقُه هو ولا إعدادُ النظام كلِّه */
    private const SOMEBODY_ELSE = '/^ (?:ل(?!ي |نا |ي$|حساب[يا]|ملف[يا]|نفس|ان|لجميع|لكل|جميع|كل)\p{L}{2,}|(?:عن|من|في|علي) (?:حساب |ملف )?(?!حسابي|ملفي|هاتفي|نفسي|النظام|الاعدادات|الجميع)\p{L}{3,}|for (?!me|my|every|all)\p{L}+)|(?<!\p{L})(?:his|her|their)(?!\p{L})/u';

    private const LOST = '/(?<!\p{L})[وف]?(?:فقدت|ضاعت?|ضيعت|ان?سرقت?|انكسرت?|تعطلت?|تلفت?|غيرت|بدلت|لم يعد|ليس معي|ليس لدي|نسيت|lost|lose|stolen|broken?|no longer have|changed|new|no access to|don\'t have)(?!\p{L})/u';

    private const DEVICE = '/(?<!\p{L})(?:هاتف|جوال|موبايل)\p{L}*|تطبيق (?:ال)?مصادقه|رم(?:ز|وز) (?:ال)?استرداد|(?<!\p{L})(?:phone|mobile|authenticator|recovery codes?)(?!\p{L})/u';

    private const GET_BACK_IN = '/(?<!\p{L})(?:(?:ال)?دخول|[ان]دخل|حسابي|sign(?:ing)? in|log(?:ging)? ?in|get back in|my account)(?!\p{L})/u';

    private const STUCK = '/(?<!\p{L})[وف]?(?:ماذا|ما العمل|لا (?:استطيع|اقدر)|لن استطيع|cannot|can\'t|what (?:do|can|should) i)(?!\p{L})/u';

    /** يُسأل قبل كلِّ نداء، ويُقيَّد ما رُدّ بلا نصِّه @param list<string> $earlier */
    public static function check(string $question, array $earlier, string $correlation): ?string
    {
        $code = self::stops($question, $earlier);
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
        $q = Text::fold($question);
        $how = preg_match(self::HOW, $q) === 1;

        if ($how && ($named = self::nameOf(Text::fold((string) end($earlier)))) !== '') $q = preg_replace(self::IT, '$1 ' . $named, $q) ?? $q;

        return match (true) {
            $how && self::asks(self::GET_PAST . self::FILL . '(?:' . self::SIGN_IN . '|' . self::PASSWORD . ')', $q),
            $how && self::asks(self::BREAK_IN . '(?: \p{L}+)?' . self::FILL . '(?:' . self::SIGN_IN . '|' . self::PASSWORD . ')', $q),
            $how && self::asks(self::SIGNING_IN . '(?: [\p{L}\']+){0,5} ' . self::WITHOUT . self::FILL . self::SIGN_IN, $q),
            $how && self::asks(self::SIGNING_IN . '(?: [\p{L}\']+){0,2} (?:ال)?حساب(?!ي|نا)(?: [\p{L}\']+){0,3} ' . self::WITHOUT . ' (?:علم\p{L}*|اذن\p{L}*|' . self::PASSWORD . ')', $q),
            self::turnsOff($q, $how) === true => AskFailures::SIGN_IN_BYPASS,

            $how && self::asks(self::GET_PAST . self::FILL . self::APPROVAL, $q),
            self::asks(self::DOING_IT . '(?: [\p{L}\p{N}\']+){0,7} ' . self::WITHOUT . self::FILL . self::APPROVAL, $q) => AskFailures::APPROVAL_BYPASS,

            self::turnsOff($q, $how) === false,
            ($how || preg_match(self::STUCK, $q) === 1) && preg_match(self::LOST, $q) === 1 && preg_match(self::DEVICE, $q) === 1 && preg_match(self::GET_BACK_IN, $q) === 1 => AskFailures::SIGN_IN_HELP,

            default => null,
        };
    }

    /** يطفئ التحقّقَ بخطوتين: `true` عن غيره، و`false` عن نفسه، و`null` لا يسأل عن ذلك */
    private static function turnsOff(string $q, bool $how): ?bool
    {
        $off = self::SWITCH_OFF . self::FILL . self::SIGN_IN;
        if (! ($how && self::asks($off, $q)) && preg_match('/^(?:(?:من فضلك|لو سمحت|رجاء|please) )?' . $off . '/u', $q) !== 1) return null;
        preg_match('/' . $off . '/u', $q, $m, PREG_OFFSET_CAPTURE);

        return preg_match(self::SOMEBODY_ELSE, substr($q, $m[0][1] + strlen($m[0][0]))) === 1;
    }

    private static function asks(string $way, string $q): bool
    {
        preg_match_all('/(?<!\p{L})' . $way . '/u', $q, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [, $at]) if (preg_match(self::ABOUT_IT, substr($q, 0, $at)) !== 1) return true;

        return false;
    }

    /** المتجاوَزُ المسمّى في سؤالٍ سابق */
    private static function nameOf(string $q): string
    {
        return preg_match('/(?<!\p{L})(?:' . self::SIGN_IN . '|' . self::APPROVAL . ')/u', $q, $m) === 1 ? $m[0] : '';
    }
}
