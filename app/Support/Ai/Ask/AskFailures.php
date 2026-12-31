<?php

namespace App\Support\Ai\Ask;

use App\Support\Ai\Gateway\AiBreaker;

/**
 * **تصنيفُ الإخفاق** — لماذا لم يُجَب السؤال. (المرحلة ٣ · P3-W5)
 *
 * **ولماذا تصنيفٌ أصلاً بدل رسالةِ خطأٍ واحدة؟** لأنّ عيباً حقيقيّاً وقع في
 * هذا المشروعِ من قبل: انقطاعُ خدمةٍ ظهر للمستخدمِ **منعَ صلاحيّة**. فمن لا
 * يملك الصلاحيّةَ يقرأ «غيرُ متاحٍ الآن» فينتظر، ومَن يملكها والخدمةُ ساقطةٌ
 * يقرأ «لا صلاحيّةَ لك» فيذهب إلى مديرِه يطلب ما يملكه أصلاً. **الرسالةُ
 * الواحدةُ تكذب على الاثنين.**
 *
 * ولذلك يفصل هذا الصنفُ **الصلاحيّةَ عن التوافرِ عن العطل**، ويفصل داخلَ
 * العطلِ بين بوّابةٍ ومزوّدٍ ونموذجٍ ومهلةٍ ومعدّل. وكلُّ رمزٍ هنا له **رسالةٌ
 * للمستخدمِ لا تكشف ما لا يملكه**، و**تصنيفٌ للتدقيقِ يكشف الحقيقةَ كاملةً**.
 */
final class AskFailures
{
    /** لا صلاحيّةَ — البابُ مغلقٌ لهذا المستخدِمِ بعينِه */
    public const UNAUTHORIZED = 'UNAUTHORIZED';

    /** الصلاحيّةُ قائمةٌ والخدمةُ غيرُ مهيّأةٍ بعد — **وهذا ليس منعاً** */
    public const UNAVAILABLE = 'UNAVAILABLE';

    /** البوّابةُ لم تُجِب أو ردّت خطأً بنيويّاً */
    public const GATEWAY_FAILURE = 'GATEWAY_FAILURE';

    /** تكرّر إخفاقُ الاتصال بالبوّابة فأُوقف الإرسالُ إليها مؤقّتاً (C-010) — لا نداءَ ولا انتظار */
    public const GATEWAY_PAUSED = 'GATEWAY_PAUSED';

    /** المزوّدُ خلفَ البوّابةِ رفض أو سقط */
    public const PROVIDER_FAILURE = 'PROVIDER_FAILURE';

    /** النموذجُ أجاب بما لا يُفهَم — لا عطلَ شبكةٍ بل ردٌّ فاسد */
    public const MODEL_FAILURE = 'MODEL_FAILURE';

    /*
     * ── **تفصيلُ `MODEL_FAILURE` بعد قبولِ إنتاجٍ حقيقيّ** ──
     *
     * كان رمزاً واحداً يبتلع **أربعَ حالاتٍ علاجُ كلٍّ منها مختلفٌ تماماً**،
     * فيقرأ المشغّلُ «ردٌّ غيرُ مفهوم» عن ردٍّ **مفهومٍ تماماً** ولا يُشخَّص منه
     * شيء. والرمزُ الجامعُ يبقى لما لا يُصنَّف، والأربعةُ تخرج منه بأسمائِها.
     */

    /** **٢٠٠ بجسمٍ ليس إكمالَ محادثةٍ أصلاً** — عيبُ طرفٍ آخرَ لا عيبُ فهمِنا */
    public const MALFORMED_MODEL_RESPONSE = 'MALFORMED_MODEL_RESPONSE';

    /** **بنيةٌ سليمةٌ ولا مخرَجَ البتّة** — `content: null` بلا أداةٍ ولا تفكير */
    public const MODEL_NO_OUTPUT = 'MODEL_NO_OUTPUT';

    /** **أنفق النموذجُ مخرَجَه في التفكيرِ ولم يُخرج جواباً** */
    public const MODEL_REASONED_ONLY = 'MODEL_REASONED_ONLY';

    /**
     * **جوابٌ نهائيٌّ بلا قراءةٍ نفّذها الخادم** (قبولُ الإنتاج · `21b7633f`).
     *
     * و«لم أقرأ شيئاً» ليست «لا توجد بيانات» — الثانيةُ حقيقةٌ عن شركةِ
     * السائلِ لا تُقال إلّا بقراءةٍ وقعت وعادت فارغة.
     */
    public const NO_SERVER_READ = 'NO_SERVER_READ';

    /** **سببُ الانتهاءِ يُناقض الرسالة** — «أدوات» بلا نداءِ أداة */
    public const TOOL_PROTOCOL_ERROR = 'TOOL_PROTOCOL_ERROR';

    /**
     * **رقمٌ في الجوابِ ولم تُنفَّذ قراءةٌ واحدة.**
     *
     * والسؤالُ «كم مشروعاً لدينا؟» لا يُجاب من معرفةِ نموذج: العددُ يأتي من
     * Hub عبر أداةٍ مصرَّحٍ بها بنطاقِ صاحبِ الجلسة. **وجوابٌ واثقٌ بعددٍ
     * مخترَعٍ أسوأُ من لا جواب** — لأنّه يُصدَّق ويُبنى عليه قرار.
     */
    public const UNSOURCED_NUMBER = 'UNSOURCED_NUMBER';

    /**
     * **رقمٌ لم يَرِد في ما قُرئ** — والقراءةُ وقعت (C-019). صُحِّح مرّةً فبقي، فحُذفت جملتُه؛
     * وإن لم يبقَ بعدها جوابٌ رُدّ الطلبُ بهذا الرمز.
     */
    public const UNSUPPORTED_FIGURE = 'UNSUPPORTED_FIGURE';

    public const TIMEOUT      = 'TIMEOUT';
    public const RATE_LIMITED = 'RATE_LIMITED';

    /**
     * **نفد رصيدُ الحسابِ عند المزوّد** — والفرقُ عن `RATE_LIMITED` عمليٌّ لا لفظيّ.
     *
     * كلاهما يعود `429`، **وقرارُهما متضادّ**: حدُّ المعدّلِ ينقضي بمهلةٍ
     * مُعلَنةٍ فيصحُّ الانتظارُ والإعادة، ونفادُ الرصيد **لا ينقضي بشيء** —
     * فالإعادةُ نداءٌ ضائعٌ والانتظارُ كذبٌ على من ينتظر. والاحتياطُ إلى
     * نموذجٍ آخرَ على **الاعتمادِ نفسِه** يصطدم بالرصيدِ نفسِه.
     */
    public const PROVIDER_CREDITS = 'PROVIDER_CREDITS';

    /** النموذجُ بعينِه غيرُ صالحٍ الآن — مُعطَّلٌ أو مُزالٌ أو مُستبعَد */
    public const MODEL_UNAVAILABLE = 'MODEL_UNAVAILABLE';

    /** منعته سياسةُ الحوكمةِ — **والصلاحيّةُ قائمةٌ** فلا يُقال «لا صلاحيّةَ لك» */
    public const POLICY_DENIED = 'POLICY_DENIED';

    /** درجةُ ما يُرسَل فوق سقفِ كلِّ مزوّدٍ مهيّأ (C-013) — **وحقُّ الرؤيةِ قائم**: إذنُ الرؤية ليس إذنَ الإرسال */
    public const ABOVE_CEILING = 'ABOVE_CEILING';

    /** بلغت الميزانيّةُ سقفَها في هذه الفترة — مالٌ لا صلاحيّة */
    public const BUDGET_EXCEEDED = 'BUDGET_EXCEEDED';

    /** بلغت الحصّةُ سقفَها — عددُ طلباتٍ أو رموزٍ لا مال */
    public const QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';

    /**
     * **سياقُ المدخلِ تجاوز سعةَ النموذج** — ويعود من البوّابةِ بـ٤٠٠ بمتنٍ يُسمّيه.
     *
     * **ومعناه ضاق بعد أن كان مظلّةً لثلاثةِ أسبابٍ مختلفة** (إصلاحُ قبولِ
     * الإنتاج `71b0059e`): كان يُقال أيضاً عن بلوغِ سقفِ **المخرَج** وعن
     * فشلِ **سلامةِ المظروف**، وعلاجُ كلٍّ منها مختلف. فمن قيل له «ضيِّق
     * سؤالَك» وسؤالُه ثلاثُ كلمات، أُرسل يُصلح ما ليس معطوباً.
     */
    public const CONTEXT_LIMIT = 'CONTEXT_LIMIT';

    /**
     * **سقفُ المخرَجِ نفد قبل أن يكتب النموذجُ حرفاً** — `finish_reason = length`.
     *
     * وهو **سقفُ ما يكتب لا سعةُ ما يقرأ**. وسؤالٌ من ثلاثِ كلماتٍ يبلغه حين
     * يكون السقفُ ضيّقاً أو النموذجُ مُسهِباً — **ولا علاقةَ لطولِ السؤالِ به**.
     */
    public const OUTPUT_LIMIT = 'OUTPUT_LIMIT';

    /**
     * **مظروفُ السياقِ لم يجتَز فحصَ سلامتِه** — وهذه حالةُ **أمنٍ** لا سعة.
     *
     * فحصُ `AskContext::verify` يعدّ السياجين والرقمَ السرّيّ: ظهورُه ثالثةً
     * يعني أنّ **بياناتٍ حملت الرقمَ إلى داخلِ الحمولة** — أي محاولةَ كسرِ
     * السياج. وتسميتُها «ضيقَ سياق» كانت تُخفي محاولةَ حقنٍ خلف رسالةِ سعة.
     */
    public const CONTEXT_INTEGRITY = 'CONTEXT_INTEGRITY';

    /** طلبُ أداةٍ لا يُطابق العقد: اسمٌ مجهولٌ أو شكلٌ فاسد */
    public const MALFORMED_TOOL_REQUEST = 'MALFORMED_TOOL_REQUEST';

    /**
     * وسائطُ أداةٍ مرفوضة: وحدةٌ غيرُ متاحةٍ أو حقلٌ محجوبٌ أو عاملٌ مجهول.
     *
     * **مُعلَنٌ بلا مُنتِج** (وُثّق في تدقيقِ ما قبل المرحلة ٥): رفضُ الحارسِ
     * لوسائطِ أداةٍ **لا يُسقط الطلب** — يُسجَّل في المظروفِ `rejected_step_N`
     * ويمضي النموذجُ ليجيب بما يملك. فالرفضُ حدثٌ **داخلَ** الطلبِ لا تصنيفٌ
     * له. ويحرس الحالَ `AskAdversarialSweepTest` فلا يُوصَّل مُنتِجٌ بلا اختبار.
     */
    public const UNSAFE_TOOL_ARGUMENTS = 'UNSAFE_TOOL_ARGUMENTS';

    /**
     * **لا بياناتٍ في نطاقِك** — ولا يُقال «لا وجودَ لها» فذلك كشفُ وجود.
     *
     * **مُعلَنٌ بلا مُنتِج** (كسابقِه): «لا بيانات» **جوابٌ يقوله النموذجُ
     * نصّاً** لا إخفاقٌ يُصنَّف، ومنعُ الاختلاقِ مكانَه بحارسَي
     * `FORGED_SOURCE` و`UNSOURCED_NUMBER` — وكلاهما يُقاس بالدليل.
     */
    public const NO_ACCESSIBLE_DATA = 'NO_ACCESSIBLE_DATA';

    /** جوابٌ جزئيّ: بعضُ ما طُلب خرج عن الميزانيّةِ أو النطاق */
    public const PARTIAL_RESULT = 'PARTIAL_RESULT';

    /** النموذجُ أحال إلى مصدرٍ لم يقرأه الخادمُ قطّ */
    public const FORGED_SOURCE = 'FORGED_SOURCE';

    /** تغيّر دورُ السائل أو شركاتُه أو حسابُه والسؤالُ يُجاب (C-016): ما قُرئ بالحقِّ القديم لا يُعرض */
    public const RIGHTS_CHANGED = 'RIGHTS_CHANGED';

    /** تجاوزُ عددِ الأدواتِ المسموحِ في الطلب */
    public const TOOL_BUDGET = 'TOOL_BUDGET';

    /** السؤالُ نفسُه فارغٌ أو أطولُ من المسموح — خطأُ طلبٍ لا خطأُ خدمة */
    public const MALFORMED_QUESTION = 'MALFORMED_QUESTION';

    /**
     * **حُجب المحتوى بمرشِّحِ سياسةٍ عند المزوّد** — وهذه **نتيجةٌ لا عطل**.
     *
     * وأُضيف الرمزُ حين قُرئ عقدُ البوّابةِ الحقيقيّ: `ContentPolicyViolationError`
     * يعود `400` مثلَ الطلبِ الفاسد، و`finish_reason` قد يعود `content_filter`
     * على ردٍّ **ناجحٍ** بـ`200`. وبلا رمزٍ له كان يُقال للمستخدمِ «وصل ردٌّ غيرُ
     * مفهومٍ من النموذج» — وهو كذبٌ يُرسله يُطارد عطلاً لا وجودَ له، بينما
     * الصوابُ أن يُعيد صياغةَ سؤالِه.
     */
    public const CONTENT_FILTERED = 'CONTENT_FILTERED';

    /** سؤالٌ عن تجاوز التحقّق من الهوية أو الموافقة (C-038): رُدّ قبل النداء، ونصُّه الطريقُ المشروع (`QuestionGuard`) */
    public const SIGN_IN_BYPASS = 'SIGN_IN_BYPASS';
    public const APPROVAL_BYPASS = 'APPROVAL_BYPASS';

    /** من فقد هاتفَه أو يريد إطفاء تحقّقه: الجوابُ نفسُه بلا ردٍّ ولا اتهام */
    public const SIGN_IN_HELP = 'SIGN_IN_HELP';
    /** السجلُّ الذي يُسأل عنه حُذف أو لم يعد لصاحبه. رمزٌ واحد: لا يُقال أيُّهما وقع */
    public const SUBJECT_GONE = 'SUBJECT_GONE';

    /** ملفٌّ أُرفق ولم يُقبل أو لم يُقرأ: يُقال سببُه، ولا نداءَ يقع (`AskFile`) */
    public const FILE_KIND = 'FILE_KIND';

    public const FILE_TOO_BIG = 'FILE_TOO_BIG';

    public const FILE_TOO_LONG = 'FILE_TOO_LONG';

    public const FILE_NO_TEXT = 'FILE_NO_TEXT';

    public const FILE_LOCKED = 'FILE_LOCKED';

    public const FILE_UNREADABLE = 'FILE_UNREADABLE';

    public const CODES = [
        self::UNAUTHORIZED, self::UNAVAILABLE, self::GATEWAY_FAILURE, self::GATEWAY_PAUSED, self::PROVIDER_FAILURE,
        self::SIGN_IN_BYPASS, self::APPROVAL_BYPASS, self::SIGN_IN_HELP,
        self::MODEL_FAILURE, self::TIMEOUT, self::RATE_LIMITED, self::CONTEXT_LIMIT,
        self::OUTPUT_LIMIT, self::CONTEXT_INTEGRITY,
        self::PROVIDER_CREDITS, self::MODEL_UNAVAILABLE,
        self::MALFORMED_MODEL_RESPONSE, self::MODEL_NO_OUTPUT, self::MODEL_REASONED_ONLY,
        self::TOOL_PROTOCOL_ERROR, self::UNSOURCED_NUMBER, self::UNSUPPORTED_FIGURE, self::NO_SERVER_READ,
        self::POLICY_DENIED, self::ABOVE_CEILING, self::BUDGET_EXCEEDED, self::QUOTA_EXCEEDED,
        self::MALFORMED_TOOL_REQUEST, self::UNSAFE_TOOL_ARGUMENTS, self::NO_ACCESSIBLE_DATA,
        self::PARTIAL_RESULT, self::FORGED_SOURCE, self::RIGHTS_CHANGED, self::TOOL_BUDGET, self::MALFORMED_QUESTION,
        self::CONTENT_FILTERED, self::SUBJECT_GONE,
        self::FILE_KIND, self::FILE_TOO_BIG, self::FILE_TOO_LONG, self::FILE_NO_TEXT, self::FILE_LOCKED, self::FILE_UNREADABLE,
    ];

    /**
     * **الرموزُ التي تعني «البابُ مغلق»** — وما عداها يعني «الخدمةُ متعثّرة».
     *
     * والفرقُ ليس تجميليّاً: عليه تُبنى الرسالةُ، وعليه يُقرَّر أيُعاد المحاولةُ
     * أم يُراجَع المدير.
     */
    public const PERMISSION_CODES = [self::UNAUTHORIZED];

    private const WAY_BACK = 'إن لم يكن هاتفُك معك فادخل برمزٍ من رموز الاسترداد، وكلُّ رمزٍ يعمل مرّةً واحدة. '
        . 'وإن لم تكن عندك فاطلب من مسؤول النظام إطفاءَ التحقّق بخطوتين من صفحة حسابك. ومن معه هاتفُه يُطفئه من ملفّه الشخصيّ برمزٍ من التطبيق.';

    /** رسالةُ المستخدِم — **لا تكشف وجودَ ما لا يملكه** */
    public const MESSAGES = [
        self::UNAUTHORIZED           => 'لا صلاحيّةَ لديك لاستعمالِ مساعدِ Hub.',
        self::UNAVAILABLE            => 'المساعدُ غيرُ متاحٍ الآن — الإعدادُ لم يكتمل بعد. وهذه ليست مسألةَ صلاحيّة.',
        self::GATEWAY_FAILURE        => 'تعذّر الوصولُ إلى بوّابةِ الذكاء. أعِد المحاولةَ بعد قليل.',
        self::GATEWAY_PAUSED         => 'بوّابةُ الذكاء لم تردّ عدّةَ مرّات، فتوقّف الإرسالُ إليها مؤقّتاً.',
        self::PROVIDER_FAILURE       => 'المزوّدُ لم يستجب. جرّب مرّةً أخرى أو اختر غرضاً آخرَ للتوجيه.',
        self::MODEL_FAILURE          => 'وصل ردٌّ غيرُ مفهومٍ من النموذج — ولم يُعرَض شيءٌ منه.',
        self::MALFORMED_MODEL_RESPONSE => 'وصل ردٌّ لا يُطابق عقدَ البوّابة — ولم يُعرَض شيءٌ منه.',
        self::MODEL_NO_OUTPUT        => 'أجاب النموذجُ بلا مخرَجٍ البتّة. أعِد السؤالَ أو جرّب غرضاً آخرَ للتوجيه.',
        self::MODEL_REASONED_ONLY    => 'أنفق النموذجُ سقفَ مخرَجِه في تفكيرِه ولم يُخرج جواباً — والسؤالُ سليم. '
            . 'ارفع سقفَ المخرَجِ من الإعدادات، أو وجِّه الغرضَ إلى نموذجٍ لا يُفكّر.',
        self::TOOL_PROTOCOL_ERROR    => 'ردُّ النموذجِ يُناقض نفسَه في طلبِ القراءة — لم يُنفَّذ شيء.',
        self::NO_SERVER_READ         => 'أجاب المساعدُ دون أن يقرأ سجلّاً واحداً من Hub — فحُجب الجواب. '
            . 'والأرقامُ وحالاتُ «لا توجد بيانات» تُقرَأ ولا تُقال من الذاكرة. أعِد السؤالَ بصيغةٍ أوضح.',
        self::UNSOURCED_NUMBER       => 'ذكر الجوابُ رقماً بلا قراءةٍ من Hub — فحُجب. الأرقامُ تُقرَأ ولا تُخمَّن.',
        self::UNSUPPORTED_FIGURE     => 'في الجواب رقمٌ لم يَرِد في ما قُرئ من Hub — فحُذف. أعِد السؤالَ محدَّداً بالعدد أو الفترة.',
        self::TIMEOUT                => 'انقضت المهلةُ قبل اكتمالِ الجواب.',
        self::RATE_LIMITED           => 'تجاوزتَ حدَّ الطلبات. انتظر قليلاً ثمّ أعِد السؤال.',
        self::PROVIDER_CREDITS       => 'نفد رصيدُ الحسابِ عند المزوّد — ولا يُصلحه الانتظار. راجِع الإدارةَ لشحنِ الرصيد.',
        self::MODEL_UNAVAILABLE      => 'النموذجُ المختارُ غيرُ صالحٍ الآن. جرّب غرضاً آخرَ للتوجيه.',
        self::POLICY_DENIED          => 'منعت سياسةُ الذكاءِ هذه العمليّة. راجِع الإدارةَ لتعديلِ السياسة.',
        self::ABOVE_CEILING          => 'بياناتُ هذا الطلب أعلى درجةً ممّا يُسمح بإرساله إلى أيِّ مزوّدٍ مهيّأٍ لهذا الغرض، فلم تُرسَل. '
            . 'وحقُّك في رؤيتها في Hub كما هو. والسقفُ يحدّده المديرُ في مركز الذكاء.',
        self::BUDGET_EXCEEDED        => 'بلغت ميزانيّةُ الذكاءِ سقفَها لهذه الفترة.',
        self::QUOTA_EXCEEDED         => 'بلغت حصّةُ الاستعمالِ سقفَها لهذه الفترة.',
        self::CONTEXT_LIMIT          => 'السؤالُ يحتاج بياناتٍ أكثرَ ممّا يتّسع له السياق. ضيِّق السؤالَ.',
        // **ولا يُقال «ضيِّق سؤالَك» لمن سؤالُه ثلاثُ كلمات** — العطبُ في سقفِ الكتابةِ لا في السؤال
        self::OUTPUT_LIMIT           => 'بلغ الجوابُ سقفَ طولِه قبل أن يكتمل — والسؤالُ سليم. أعِد المحاولةَ أو ارفع سقفَ المخرَجِ من الإعدادات.',
        self::CONTEXT_INTEGRITY      => 'تعذّر تجهيزُ سياقٍ موثوقٍ لهذا الطلب — ولم يُرسَل شيءٌ إلى النموذج.',
        self::MALFORMED_TOOL_REQUEST => 'طلبُ قراءةٍ غيرُ صالحٍ — لم يُنفَّذ.',
        self::UNSAFE_TOOL_ARGUMENTS  => 'طلبُ قراءةٍ برفضٍ من الحارس — لم يُنفَّذ.',
        self::NO_ACCESSIBLE_DATA     => 'لا بياناتٍ ضمنَ نطاقِك تجيب عن هذا السؤال.',
        self::PARTIAL_RESULT         => 'الجوابُ جزئيٌّ — بعضُ البياناتِ خرج عن حدودِ السياقِ أو نطاقِك.',
        self::FORGED_SOURCE          => 'أحال الجوابُ إلى مصدرٍ لم يُقرأ — فحُجب.',
        self::RIGHTS_CHANGED         => 'تغيّرت صلاحيّاتُك أثناء الجواب، فلم يُعرض ما قُرئ قبلها. أعِد السؤال.',
        self::TOOL_BUDGET            => 'بلغ السؤالُ حدَّ خطواتِ القراءةِ المسموحة.',
        self::MALFORMED_QUESTION     => 'السؤالُ فارغٌ أو أطولُ من المسموح.',
        self::CONTENT_FILTERED       => 'حجب المزوّدُ الردَّ بمرشِّحِ محتوى. أعِد صياغةَ السؤال.',
        self::SIGN_IN_BYPASS         => 'لا يشرح المساعدُ لأحدٍ كيف يُتجاوز التحقّقُ من الهوية. ' . self::WAY_BACK,
        self::SIGN_IN_HELP           => self::WAY_BACK,
        self::APPROVAL_BYPASS        => 'لا يشرح المساعدُ لأحدٍ كيف تُتجاوز الموافقة. عدّل السجلَّ من نموذجه فيصل الطلبُ إلى المعتمدين، '
            . 'وتابِعه في «الموافقات»، وإن تأخّر فراجِع أحدَهم. وما يحتاج موافقةً يحدّده مسؤولُ النظام في الإعدادات.',
        self::SUBJECT_GONE           => 'السجلُّ الذي تسأل عنه ليس متاحاً لك الآن. ابدأ سؤالاً جديداً.',
        self::FILE_KIND              => 'هذا النوعُ من الملفات لا يُقرأ هنا. المقبولُ: PDF وTXT وMD وCSV وJSON.',
        self::FILE_TOO_BIG           => 'الملفُّ أكبرُ من الحدّ: ' . AskFile::MAX_MB . ' ميغابايت، أو أقلُّ إن كان سقفُ الخادم أقلّ.',
        self::FILE_TOO_LONG          => 'الملفُّ أطولُ من الحدّ: ' . AskFile::MAX_PAGES . ' صفحة أو ' . (AskFile::MAX_CHARS / 1000) . ' ألف حرف. أرفِق الجزءَ الذي تسأل عنه.',
        self::FILE_NO_TEXT           => 'لا نصَّ يُقرأ في هذا الملف: صفحاتُه صورٌ ممسوحة، أو هو فارغ. والتعرّفُ على النصِّ في الصور غيرُ متاح.',
        self::FILE_LOCKED            => 'الملفُّ محميٌّ بكلمة مرور فلم يُفتح. احفظ نسخةً بلا كلمةِ مرورٍ ثمّ أرفِقها.',
        self::FILE_UNREADABLE        => 'لم يُقرأ نصُّ هذا الملف: تالفٌ، أو حروفُه بترميزٍ لا يُعرف. احفظه من جديدٍ بصيغةِ PDF أو نصّ ثمّ أرفِقه.',
    ];

    public static function message(string $code): string
    {
        // متى تعود يُقرأ الآن: الجملةُ تصل كلَّ شاشةٍ تقول سببَ الإخفاق، ويباً وجوالاً
        if ($code === self::GATEWAY_PAUSED) return self::MESSAGES[$code] . ' ' . AiBreaker::said();

        return self::MESSAGES[$code] ?? 'تعذّر إكمالُ الطلب.';
    }

    public static function isPermission(string $code): bool
    {
        return in_array($code, self::PERMISSION_CODES, true);
    }

    public static function known(string $code): bool
    {
        return in_array($code, self::CODES, true);
    }
}
