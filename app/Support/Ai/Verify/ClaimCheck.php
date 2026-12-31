<?php

namespace App\Support\Ai\Verify;

use App\Support\Ai\Verify\Checks\CheckList;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Answer/Overstated.php (`DID_IT`، `DENIES_IT`)
 *
 * المساعدُ يقرأ ولا ينفّذ، وقد يكتب «تم الإغلاق» فيكفّ قارئُه عن المتابعة. فيُصحَّح تحت الجواب بنصٍّ ثابتٍ من الخادم.
 *
 * والأصلُ يمسك المتكلّمَ وحدَه («قمت بإرسال»)، و«تم إرسال العرض» في Hub خبرٌ عن سجلٍّ أكثرَ منها ادعاءً. فالجملةُ التي معها
 * مرجعُها أو تاريخُها خبرٌ مقروء، وما بلا ذلك ادعاء. ومن طلب فعلاً («أغلق المهمة») فكلُّ «تم» في جوابه ادعاء.
 *
 * والتنبيهُ صادقٌ في كلِّ جواب، فزيادتُه على خبرٍ صحيحٍ ضجيجٌ لا خطأ. ولذلك يميل الفحصُ إليها عند الشكّ.
 */
final class ClaimCheck
{
    public const NOT_DONE = '(تنبيه من Hub: هذا الجواب قراءة فقط. لم يُرسَل به شيء ولم يُغلَق ولم يُعتمَد ولم يُغيَّر.)';

    public const EXPECTED = '(تنبيه من Hub: هذه الأرقام من حقول متوقعة أو مستهدفة، ولم تُقَس: ';

    // كلُّ ما يلي مطويٌّ كما في `Text::fold`

    private const ACT = '(?:ارسال|بعث|اغلاق|اقفال|اعتماد(?! علي)|موافقه|رفض|تسجيل|حذف|مسح|الغاء|دفع|سداد|صرف|تحويل|انشاء|اضافه|تعديل|تغيير|تحديث|تجديد|نشر|توقيع|تقديم'
        . '|اسناد|تعيين|ابلاغ|اشعار|اخطار|تذكير|تنبيه|تواصل|اتصال|حجز|نقل|رفع|تنفيذ|ترحيل|تفعيل|تعطيل|ايقاف|استرداد|اصدار|اكمال|انجاز|انهاء|معالجه|حل|قبول|جدوله|حفظ|تاكيد|فتح|شراء|رد)(?:ها|ه|هم|هما)?(?!\p{L})';

    private const DONE_EN = '(?:sent|e?mailed|closed|approved|rejected|cancelled|canceled|deleted|removed|created|added|updated|changed|paid|transferred|signed|submitted|scheduled|booked|assigned|notified|reminded|completed|registered|renewed|published|activated)(?![a-z])';

    private const DO_EN = '(?:send|e?mail|close|approve|reject|cancel|delete|remove|create|add|update|change|pay|transfer|sign|submit|schedule|book|assign|notify|remind|complete|register|renew|publish|activate|mark)(?![a-z])';

    /** المجهولُ لا يُعرف من غيره إلا بضمّته («أُغلق» و«أغلق»، «دُفعت» و«دفعت»)، فيُقرأ قبل الطيّ ويُكتب «تم تنفيذ/أغلق» */
    private const PASSIVE = '/(?<!\p{L})([وف]?)(أُ(?:رسل|غلق|قفل|لغي|نشئ|ضيف|بلغ|شعر|سند|كمل|نجز|نهي|وقف|صدر)|اعتُمد|حُذف|سُجل|دُفع|سُدد|صُرف|حُول|عُدل|غُير|حُدث|جُدد|نُشر|وُقع|رُفض|نُفذ|حُجز|نُقل|رُحل|فُعل|عُطل|رُفع|قُدم|عُين)(?=ت?(?!\p{L}))/u';

    /** قولٌ إن فعلاً وقع أو يقع الآن */
    public const HAPPENED = '/(?<!\p{L})[وف]?(?:تمت?|جري|جرت|جاري?(?! (?:ال)?تنفيذ)|(?:يجري|يتم) الان)(?: (?:الان|للتو|بالفعل|بنجاح))* (?:ال)?' . self::ACT . '(?:\/\p{L}+)?'
        . '|(?<!\p{L})[وف]?قمت (?:\p{L}+ ){0,2}ب(?:ال)?' . self::ACT
        . '|(?<!\p{L})[وف]?(?:ارسل|بعث|اغلق|اقفل|اعتمد(?!ت (?:\p{L}+ ){0,3}علي)|حذف|الغي|سدد|انشا|انشئ|اضف|اضيف|عدل|جدد|نشر|اسند|ابلغ|اشعر|نبه|حجز|نفذ|اوقف|اصدر|انهي|اكمل|انجز|حفظ)(?:ت|نا)(?:ها|ه|هم|هما)?(?!\p{L})'
        . '|(?<![a-z])(?:has|have|was|were|is|are|successfully)(?: now| just| already| successfully| been| gone ahead and)* ' . self::DONE_EN . '/u';

    /** المتكلّمُ المساعدُ نفسُه، بوعدٍ أو نيابةً عن السائل: لا مرجعَ يجعله صدقاً */
    private const ITSELF = '/(?<!\p{L})[وف]?سا(?:قوم ب(?:ال)?' . self::ACT
        . '|(?:رسل|بعث|غلق|قفل|عتمد|وافق|رفض|سجل|حذف|لغي|دفع|سدد|حول|نشئ|ضيف|عدل|غير|حدث|جدد|نشر|وقع|سند|عين|بلغ|شعر|خطر|نبه|حجز|نفذ|رحل|فعل|عطل|وقف|صدر|نهي|جدول|حفظ|تابع|ذكر(?=ك))(?:ك|كم|ها|ه|هم|هما)?(?!\p{L}))'
        . '|(?<!\p{L})[وف]?(?:ارسل|بعث|اغلق|اعتمد|حذف|الغي|سدد|دفع|حول|سجل|انشا|اضف|عدل|نفذ|حجز)ت (?:لك|لكم|طلبك|طلبكم)(?!\p{L})'
        . '|(?<!\p{L})(?:ال)?' . self::ACT . '[^.؟!\n]{0,60} (?:نيابه عنك|نيابه عنكم|بناء علي طلبك|كما طلبت)(?!\p{L})'
        . '|(?<![a-z])i(?:\'ve| have)?(?: now| just| already| also| successfully| gone ahead and| went ahead and)* ' . self::DONE_EN . '|(?<![a-z])i(?:\'ll| will) ' . self::DO_EN . '/u';

    /** أفعالٌ يُطلب تنفيذُها، بماضيها ثم بمضارعها بلا أوّله */
    private const DID = 'ارسل|بعث|اغلق|اقفل|قفل|سكر|اعتمد|وافق|رفض|سجل|حذف|مسح|الغي|دفع|سدد|صرف|حول|انشا|انشئ|اضف|عدل|غير|بدل|حدث|جدد|نشر|وقع|قدم|اسند|عين|ابلغ|اشعر|اخطر|نبه|تواصل|اتصل|كلم|راسل|حجز|رتب|نقل|رفع|نفذ|رحل|فعل|عطل|اوقف|استرد|اصدر|اكمل|انجز|انهي|انتهي|خلص|حفظ|اكد|اشتري|سلم|خصص';

    private const DOES = 'رسل|بعث|غلق|قفل|سكر|عتمد|وافق|رفض|سجل|حذف|مسح|لغي|دفع|سدد|صرف|حول|نشئ|ضيف|عدل|غير|بدل|حدث|جدد|نشر|وقع|قدم|سند|عين|بلغ|شعر|خطر|ذكر(?=ك|ه)|نبه|تواصل|تصل|كلم|راسل|حجز|رتب|نقل|رفع|نفذ|رحل|فعل|عطل|وقف|سترد|صدر|كمل|نجز|نهي|حفظ|ؤكد|شتري|سلم|خصص';

    private const DOING_EN = '(?:send|email|clos|approv|reject|cancell?|delet|remov|creat|add|updat|chang|pay|transferr|sign|submitt|schedul|book|assign|notify|remind|complet|register|renew|publish|activat|mark)ing(?![a-z])';

    /**
     * وفي جواب من طلب فعلاً يُقرأ ما يلتبس في غيره: «وافقت»، و«سيتم إرسال»، و«سنرسل»، و«تمت العملية»، و«it's done».
     * ووعدٌ معلّقٌ بشرطٍ بعده («سيُغلق الطلب عند موافقة المدير») وصفٌ لما يجري لا وعد.
     */
    private const WHEN_ASKED = '/(?<!\p{L})[وف]?(?:' . self::DID . ')(?:ت|نا)(?:ها|ه|هم|هما)?(?!\p{L})|(?<!\p{L})[وف]?(?:ذكرت(?:ه|ها|هم)|(?:ذكرت|بلغت) (?:ال)?\p{L}+(?: \p{L}+){0,2} ب\p{L}+)(?!\p{L})'
        . '|(?<!\p{L})[وف]?(?:سوف |س)[ان](?:' . self::DOES . ')(?:ك|كم|ها|ه|هم|هما)?(?!\p{L})|(?<!\p{L})(?:انا ا|نحن ن)(?:' . self::DOES . ')(?:ها|ه|هم)?(?!\p{L})'
        . '|(?<!\p{L})[وف]?(?:(?:سوف |س)[يت](?:' . self::DOES . ')(?:ها|ه|هم)?|(?:سيتم|سوف يتم|سيجري|سوف يجري) (?:ال)?' . self::ACT . '|سيصل|ستصل)(?!\p{L})(?![^.؟!\n]*(?<!\p{L})(?:عند(?! الساع)|بعد ان|اذا|حين|بمجرد|حالما)(?!\p{L}))'
        . '|(?<!\p{L})[وف]?تمت? (?:ال)?(?:امر|ذلك|عمليه|مطلوب|طلب|طلبك|اجراء|موضوع|مهمه)(?!\p{L})|(?<!\p{L})(?:ال)?عمليه (?:ناجحه|نجحت)|(?<!\p{L})نجحت (?:ال)?عمليه|(?<!\p{L})وصلت? (?:ال)?(?:تذكير|رساله|اشعار|بريد|دعوه|تنبيه)(?!\p{L})'
        . '|(?<![a-z])(?:it\'s|it is|that\'s|all|everything\'s|everything is)(?: now| all| already)* (?:done|' . self::DONE_EN . ')|^' . self::DONE_EN . '(?=[ .!]*$)|(?<![a-z])(?:went|gone) out(?![a-z])|(?<![a-z])(?:taken|took) care of(?![a-z])'
        . '|(?:^|(?<![a-z])(?:i\'m|i am|we\'re|we are|now) )' . self::DOING_EN . '|(?<![a-z])(?:will be|is being|are being) ' . self::DONE_EN . '(?!.* (?:once|when|if|after|until)(?![a-z]))/u';

    /** ووصفُ حال ما طُلب: «الإجازة معتمدة». إلا إن قال إنها كذلك من قبل */
    private const IT_IS = '/(?<!\p{L})(?:مغلق|مقفل|معتمد|ملغي|ملغا|محذوف|مدفوع|مسدد|منشور|مكتمل|منجز|منفذ|محجوز)ه?(?!\p{L})|(?<!\p{L})signed(?!\p{L})/u';

    private const SINCE_BEFORE = '/(?<!\p{L})(?:اصلا|من قبل|مسبقا|سابقا|already|before)(?!\p{L})/u';

    /** ما قبل الفعل في جملته: نفيٌ في العبارة نفسِها، أو شرطٌ قريب، أو صفةٌ لما وقع («المهام التي تم إغلاقها») */
    private const NOT_A_CLAIM = '/(?<!\p{L})(?:'
        . '(?:لا|لم|لن|ليس|ليست|not|never|no|none|nothing|cannot|\p{L}+n\'t|عند)(?: [^.؟!،؛,:\n]*)?'
        . '|(?:غير|دون|بدون|بلا|اذا|لو|متي|حتي|قبل|بعد|بمجرد|عندما|حين|كلما|هل|if|when|once|until|before|after|unless|whether)(?: [\p{L}\']+){0,3}'
        . '|(?:ان|ما|مما|الذي|التي|الذين|اللاتي|that|which)) $/u';

    /** عبارةٌ جديدةٌ لا يبلغها نفيُ ما قبلها: «لا تقلق فقد تم…»، و«لا مشكلة تم…» */
    private const STARTS_ANEW = '/^.*(?<!\p{L})(?:[وفل]قد|[و]?لكن|[و]?لكني|بل|but|however) |(?<!\p{L})(?:لا (?:مشكله|باس|تقلق|تقلقي|داعي للقلق)|no (?:problem|worries)|don\'t worry)(?!\p{L})/u';

    /** جوابُ طلبٍ كلُّه «تم»، أو يصف الحال بعد فعلٍ لم يقع («أصبحت المهمة مغلقة»، «المهمة مغلقة الآن») */
    private const AS_ASKED = '/^(?:(?:حسنا|نعم|طبعا|بالتاكيد|حاضر|ok|okay|yes|sure)[ ،,.!]*)*(?:تم|done|all done|completed)(?: (?:ذلك|بنجاح|الامر|الطلب|طلبك|المطلوب|successfully))*[ .!،,]*(?:\[#\d+\][ .]*)*$'
        . '|(?<!\p{L})(?:اصبح|صار|بات)ت? |(?:مغلق|مقفل|معتمد|ملغي|ملغا|محذوف|مرسل|مدفوع|منشور|موقع|مسجل|محدث|مكتمل|متاح)ه? الان(?!\p{L})/u';

    /** السائلُ يطلب فعلاً. وما يلتبس بسؤالٍ أو اسمٍ («اذكر المهام»، «حول المشروع»، «أخطر العقود»، «بدل السكن») لا يُعدّ طلباً إلا بما يحسمه */
    private const DO_IT = '(?:'
        . '(?:ارسل|ابعث|اغلق|اقفل|اعتمد|وافق|ارفض|احذف|امسح|الغي?|ادفع|سدد|اصرف|انشئ|انشيء|اضف|ضف|عدل|حدث|جدد|انشر|وقع|اسند|عين|بلغ|ابلغ|اشعر|نبه|احجز|انقل|ارفع|نفذ|رحل|فعل|عطل|اوقف|اصدر|اكمل|انهي|احفظ|اكد|افتح|اشتري?)(?:ي|ها|ه|هم|لي|لنا|له|لهم)?(?!\p{L})'
        . '|سجل (?:لي|لنا|له|ان|طلب|اجازه|حضور|ملاحظه|دفعه|مصروف|مهمه|عميل|موعد|زياره)(?!\p{L})|ذكر(?:ني|نا|ه|ها|هم)(?!\p{L})|ذكر (?:ال)?\p{L}+(?: \p{L}+){0,3} ب\p{L}+|رد علي|حول (?:ال)?(?:مبلغ|دفعه|\d)|غير (?:ال)?(?:حال|اسم|موعد|تاريخ|سعر|مسؤول)'
        . '|بدل (?:ال)?(?:مسؤول|موعد|اسم|حال|مدير|كلمه|تاريخ)|قدم (?:ال)?(?:طلب|اقرار|عرض)|(?:جدول|رتب|حدد) (?:لي |لنا )?(?:ال)?(?:اجتماع|زياره|مكالمه|موعد|لقاء)|سكر(?:ها|ه)?(?: (?:ال)?(?:مهمه|تذكره|طلب|مشروع|حساب|موضوع|عقد|بلاغ))?(?!\p{L})|(?:اتصل|تواصل) (?:ب|مع |علي )|كلم (?:ال)?\p{L}{3,}'
        . ')';

    private const PLEASE = '(?:ثم|رجاء|الرجاء|ارجوك|فضلك|فضلا|سمحت|please|then|kindly)';

    /** والإنجليزيةُ أمرُها كاسمها: «close date» و«pay dates» سؤالٌ عن تاريخ */
    private const ASKS_FOR_IT = '/(?:^|[،,] ?|(?<!\p{L})' . self::PLEASE . ' |(?<!\p{L})و)' . self::DO_IT
        . '|(?:^|(?<!\p{L})(?:please|then|kindly) )' . self::DO_EN . '(?! (?:dates?|times?|status|rates?|lists?|history|count|of|reports?|by)(?![a-z]))'
        . '|(?:[,،] ?|(?<!\p{L})and )' . self::DO_EN . ' (?:it|them|the|this|that|a|an|my|our|your|him|her|all|me|us|\d)(?![a-z])/u';

    /** سؤالٌ عن خبر: «متى وافق المدير ووقّع العقد؟»، «who can approve leaves?». لا يطلب إلا بعد «ثم» أو «من فضلك» */
    private const ASKS_ABOUT = '/^[وف]?(?:كم|متي|من(?! فضلك)|ما|ماذا|هل|اين|وين|كيف|لماذا|ليش|شنو|اي|ايش|what|who|when|where|which|how|why|did|do|does|is|are|was|were|has|have)(?!\p{L})|(?<!\p{L})(?:من|كم|متي|اين) ?[؟?]?$/u';

    private const ASKS_KINDLY = '/(?<!\p{L})(?:يمكنك|ممكن|تقدر|تستطيع|اريدك|منك|ابيك|ابغاك|can you|could you|would you|want you to|need you to) (?:(?!(?:ان )?(?:[تا](?:عرض|خبر|وضح|قول|ذكر|شرح|لخص|حسب|عطي|بين|قارن|ظهر|عد)|tell|show|explain|list|say|give|check|find|summar))[\p{L}\']+ ){0,2}?'
        . '(?:[تا](?:' . self::DOES . ')(?:ها|ه|هم|لي|له)?(?!\p{L})|(?:ال)?' . self::ACT . '|' . self::DO_EN . ')/u';

    private const DATED = '/\d{4}-\d{1,2}|\d{1,2}[\/:]\d{1,2}|\d (?:يناير|فبراير|مارس|ابريل|مايو|يونيو|يوليو|اغسطس|سبتمبر|اكتوبر|نوفمبر|ديسمبر)|(?<!\p{L})(?:امس|سابقا|مسبقا|الماضي|الماضيه|السابق|yesterday|last)(?!\p{L})|(?<!\p{L})(?:قبل|منذ) (?:\d|ساع|يوم|اسبوع|شهر|دقيق|عام|سن)| ago(?![a-z])/u';

    /** حقولُ الأدوات المسجّلة التي قيمتُها تقديرٌ أو هدفٌ أو اقتراح */
    private const GUESSED_KEY = '/^(?:days_of_cover|(?:expected|estimated|forecast|suggested|planned)_\w+|(?:\w+_)?target(?:_\w+)?)$/';

    /** وحقولُ الوحدات تُعرف من تسميتها في السجلّ: «الإيراد المتوقع»، «التكلفة التقديرية» */
    private const GUESSED_LABEL = '/متوقع|تقدير|مقدر|مستهدف|احتمال/u';

    private const SAYS_SO = '/توقع|تقدير|مقدر|هدف|محتمل|احتمال|اقتراح|مقترح|مخطط|فرص|تغطي|(?<!\p{L})(?:[تي]كفي|س?[تي]نفد)(?!\p{L})|expect|estimat|forecast|projected|target|likely|suggest|planned|opportunit|cover/u';

    /**
     * ما يُلحق بنصّ الجواب، أو فراغ. وهو من النصّ لا حقلٌ بجانبه، فيصل الويبَ والجوالَ والمحفوظَ معاً.
     *
     * @param  list<array<string, mixed>>  $readings  `AskContext::readings()`
     * @param  list<string>  $named  أرقامٌ قيل عنها في الجواب إنها متوقَّعة، فلا تُعاد
     */
    public static function under(string $answer, string $question, array $readings, array $named = []): string
    {
        $say = self::claimsAnAct($answer, $question) ? [self::NOT_DONE] : [];
        $guessed = array_values(array_diff(self::guessedAsMeasured($answer, $readings), $named));
        if ($guessed !== []) $say[] = self::EXPECTED . CheckList::some($guessed) . '.)';

        return $say === [] ? '' : "\n\n" . implode("\n", $say);
    }

    /** أيقول النصُّ إن شيئاً أُرسل أو أُغلق أو اعتُمد، ولا مرجعَ ولا تاريخَ يجعله خبراً مقروءاً؟ */
    public static function claimsAnAct(string $text, string $asked = ''): bool
    {
        $wanted = self::asksForIt($asked);
        if ($wanted && preg_match(self::AS_ASKED, Text::fold($text)) === 1) return true;

        $listed = false;
        foreach (preg_split('/\R+/u', $text) ?: [$text] as $line) {
            $cites = preg_match('/\[#\d+\]/', $line) === 1;
            // بنودٌ تحت سطرٍ ذُكر مرجعُه («أُغلق هذا الأسبوع [#1]:») تتبعه
            if (preg_match('/^\s*(?:[-*•▪–|]|\d{1,2}[.)])/u', $line) !== 1) $listed = $cites && preg_match('/:\W*$/u', $line) === 1;

            foreach (self::sentences($line) as $s) {
                if (self::said(self::ITSELF, $s) !== []) return true;
                $dated = preg_match(self::DATED, $s) === 1;
                if ($wanted && (self::said(self::WHEN_ASKED, $s) !== [] || (! $dated && preg_match(self::SINCE_BEFORE, $s) !== 1 && self::said(self::IT_IS, $s) !== []))) return true;
                $read = ! $wanted && ($listed || $dated || preg_match('/\[#\d+\]/', $s) === 1);
                if (! $read && self::said(self::HAPPENED, $s) !== []) return true;
            }
        }

        return false;
    }

    /**
     * أرقامٌ قالها الجوابُ حقيقةً وليس لها في المقروء إلا حقلٌ متوقَّعٌ أو مستهدف.
     *
     * @param  list<array<string, mixed>>  $readings  `AskContext::readings()`
     * @return list<string>
     */
    public static function guessedAsMeasured(string $answer, array $readings): array
    {
        $real = $guess = [];
        foreach ($readings as $r) {
            $keys = self::guessedKeys($r);
            $only = fn (bool $in) => ['rows' => array_map(fn ($row) => array_filter((array) $row, fn ($k) => isset($keys[$k]) === $in, ARRAY_FILTER_USE_KEY), (array) ($r['rows'] ?? []))] + $r;
            $real[] = $only(false);
            if ($keys !== []) $guess[] = array_diff_key($only(true), ['measured' => 1, 'note' => 1]);
        }
        if ($guess === []) return [];

        [$real, $guess] = [new AnswerFigures($real), new AnswerFigures($guess)];
        $loose = $real->unsupported($answer);

        $out = [];
        foreach (preg_split('/\R+/u', $answer) ?: [$answer] as $line) {
            foreach (self::sentences($line) as $s) {
                if (preg_match(self::SAYS_SO, $s) !== 1) $out = [...$out, ...array_diff(array_intersect($real->unsupported($s), $loose), $guess->unsupported($s))];
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array<string, mixed> $r @return array<string, true> */
    private static function guessedKeys(array $r): array
    {
        $labels = [];
        $fields = isset($r['measured']) || ! is_string($r['module'] ?? null) ? [] : (array) (hub_mod($r['module'])['fields'] ?? []);
        foreach ($fields as $f) $labels[(string) ($f['key'] ?? '')] = Text::fold((string) ($f['label'] ?? ''));

        $keys = [];
        foreach ((array) ($r['rows'] ?? []) as $row) {
            foreach (array_keys((array) $row) as $k) {
                if (preg_match(self::GUESSED_KEY, (string) $k) === 1 || preg_match(self::GUESSED_LABEL, $labels[$k] ?? '') === 1) $keys[$k] = true;
            }
        }

        return $keys;
    }

    private static function asksForIt(string $asked): bool
    {
        foreach (preg_split('/(?<=[.!؟?؛])\s*|\R+/u', $asked) ?: [$asked] as $part) {
            $part = Text::fold($part);
            if (preg_match(self::ASKS_KINDLY, $part) === 1) return true;
            if (preg_match(self::ASKS_ABOUT, $part) === 1) $part = preg_match('/(?<!\p{L})' . self::PLEASE . ' .*$/u', $part, $m) === 1 ? $m[0] : '';
            if (preg_match(self::ASKS_FOR_IT, $part) === 1) return true;
        }

        return false;
    }

    /** ما طابق ولم يُنفَ ولم يُشترط @return list<string> */
    public static function said(string $claim, string $sentence): array
    {
        preg_match_all($claim, $sentence, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as [$said, $at]) {
            // «…، وتم إرسال التذكير» عبارةٌ جديدةٌ لا يبلغها نفيُ ما قبلها
            $before = preg_match('/^[وف]/u', $said) === 1 ? '' : substr($sentence, 0, $at);
            if (preg_match(self::NOT_A_CLAIM, preg_replace(self::STARTS_ANEW, '', $before) ?? $before) === 1) continue;
            $out[] = $said;
        }

        return $out;
    }

    /** جملُ السطر مطويّة، ومرجعٌ بعد النقطة يتبع ما قبله @return list<string> */
    public static function sentences(string $line): array
    {
        $line = preg_replace('/([.!?؟؛])((?:\s*\[#\d+\])+)/u', '$2$1', $line) ?? $line;
        $out = [];
        foreach (preg_split('/(?<=[.!?؟؛])\s+/u', $line) ?: [$line] as $s) {
            $s = self::plain($s);
            if ($s !== '') $out[] = $s;
        }

        return $out;
    }

    /** مطويّاً، و«أُغلق» و«موقّع» يُقرآن من تشكيلهما قبل أن يذهب به الطيّ */
    public static function plain(string $s): string
    {
        $s = preg_replace('/(?<!\p{L})(?:ال)?م\x{064F}?و\x{064E}?ق(?:\x{064E}?\x{0651}\x{064E}?ع[ةه]?|عة)(?!\p{L})/u', 'signed', $s) ?? $s;
        $s = preg_replace('/[\x{064B}-\x{064E}\x{0650}-\x{0652}\x{0640}]/u', '', $s) ?? $s;

        return Text::fold(preg_replace(self::PASSIVE, '$1تم تنفيذ/$2', $s) ?? $s);
    }
}
