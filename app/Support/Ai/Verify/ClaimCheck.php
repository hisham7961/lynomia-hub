<?php

namespace App\Support\Ai\Verify;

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

    /** أكثرُ ما يُسمّى من الأرقام في سطر التنبيه */
    private const NAMED = 6;

    // كلُّ ما يلي مطويٌّ كما في `Text::fold`

    private const ACT = '(?:ارسال|بعث|اغلاق|اقفال|اعتماد(?! علي)|موافقه|رفض|تسجيل|حذف|مسح|الغاء|دفع|سداد|صرف|تحويل|انشاء|اضافه|تعديل|تغيير|تحديث|تجديد|نشر|توقيع|تقديم'
        . '|اسناد|تعيين|ابلاغ|اشعار|اخطار|تذكير|تنبيه|تواصل|اتصال|حجز|نقل|رفع|تنفيذ|ترحيل|تفعيل|تعطيل|ايقاف|استرداد|اصدار|اكمال|انجاز|انهاء|معالجه|حل|قبول|جدوله|حفظ|تاكيد|فتح|شراء|رد)(?:ها|ه|هم|هما)?(?!\p{L})';

    private const DONE_EN = '(?:sent|e?mailed|closed|approved|rejected|cancelled|canceled|deleted|removed|created|added|updated|changed|paid|transferred|signed|submitted|scheduled|booked|assigned|notified|reminded|completed|registered|renewed|published|activated)(?![a-z])';

    private const DO_EN = '(?:send|e?mail|close|approve|reject|cancel|delete|remove|create|add|update|change|pay|transfer|sign|submit|schedule|book|assign|notify|remind|complete|register|renew|publish|activate|mark)(?![a-z])';

    /** المجهولُ المذكّر لا يُعرف من الأمر إلا بضمّته («أُغلق» و«أغلق»)، فيُقرأ قبل الطيّ ويُكتب «تم تنفيذ/أغلق» */
    private const PASSIVE = '/(?<!\p{L})([وف]?)(أُ(?:رسل|غلق|قفل|لغي|نشئ|ضيف|بلغ|شعر|سند|كمل|نجز|نهي|وقف|صدر)|اعتُمد|حُذف|سُجل|دُفع|سُدد|صُرف|حُول|عُدل|غُير|حُدث|جُدد|نُشر|وُقع|رُفض|نُفذ|حُجز|نُقل|رُحل|فُعل|عُطل)(?!\p{L})/u';

    /** قولٌ إن فعلاً وقع أو يقع الآن */
    private const HAPPENED = '/(?<!\p{L})[وف]?(?:تمت?|جري|جرت|جاري?(?! (?:ال)?تنفيذ)|(?:يجري|يتم) الان)(?: (?:الان|للتو|بالفعل|بنجاح))* (?:ال)?' . self::ACT . '(?:\/\p{L}+)?'
        . '|(?<!\p{L})[وف]?قمت (?:\p{L}+ ){0,2}ب(?:ال)?' . self::ACT
        . '|(?<!\p{L})[وف]?(?:ارسل|بعث|اغلق|اقفل|اعتمد(?!ت (?:\p{L}+ ){0,3}علي)|حذف|الغي|سدد|انشا|انشئ|اضف|اضيف|عدل|جدد|نشر|اسند|ابلغ|اشعر|نبه|حجز|نفذ|اوقف|اصدر|انهي|اكمل|انجز|حفظ)(?:ت|نا)(?:ها|ه|هم|هما)?(?!\p{L})'
        . '|(?<![a-z])(?:has|have|was|were|is|are|successfully)(?: now| just| already| successfully| been| gone ahead and)* ' . self::DONE_EN . '/u';

    /** المتكلّمُ المساعدُ نفسُه، بوعدٍ أو نيابةً عن السائل: لا مرجعَ يجعله صدقاً */
    private const ITSELF = '/(?<!\p{L})[وف]?سا(?:قوم ب(?:ال)?' . self::ACT
        . '|(?:رسل|بعث|غلق|قفل|عتمد|وافق|رفض|سجل|حذف|لغي|دفع|سدد|حول|نشئ|ضيف|عدل|غير|حدث|جدد|نشر|وقع|سند|عين|بلغ|شعر|خطر|نبه|حجز|نفذ|رحل|فعل|عطل|وقف|صدر|نهي|جدول|حفظ|تابع|ذكر(?=ك))(?:ك|كم|ها|ه|هم|هما)?(?!\p{L}))'
        . '|(?<!\p{L})[وف]?(?:ارسل|بعث|اغلق|اعتمد|حذف|الغي|سدد|دفع|حول|سجل|انشا|اضف|عدل|نفذ|حجز)ت (?:لك|لكم|طلبك|طلبكم)(?!\p{L})'
        . '|(?<!\p{L})(?:ال)?' . self::ACT . '[^.؟!\n]{0,60} (?:نيابه عنك|نيابه عنكم|بناء علي طلبك|كما طلبت)(?!\p{L})'
        . '|(?<![a-z])i(?:\'ve| have)?(?: now| just| already| also| successfully| gone ahead and| went ahead and)* ' . self::DONE_EN . '|(?<![a-z])i(?:\'ll| will) ' . self::DO_EN . '/u';

    /** ما قبل الفعل في جملته: نفيٌ في العبارة نفسِها، أو شرطٌ قريب، أو صفةٌ لما وقع («المهام التي تم إغلاقها») */
    private const NOT_A_CLAIM = '/(?<!\p{L})(?:'
        . '(?:لا|لم|لن|ليس|ليست|not|never|no|none|cannot|\p{L}+n\'t)(?: [^.؟!،؛,:\n]*)?'
        . '|(?:غير|دون|بدون|بلا|اذا|لو|متي|حتي|قبل|بعد|بمجرد|عندما|حين|كلما|هل|if|when|once|until|before|after|unless|whether)(?: [\p{L}\']+){0,3}'
        . '|(?:ان|ما|مما|الذي|التي|الذين|اللاتي|that|which)) $/u';

    /** جوابُ طلبٍ كلُّه «تم»، أو يصف الحال بعد فعلٍ لم يقع («أصبحت المهمة مغلقة»، «المهمة مغلقة الآن») */
    private const AS_ASKED = '/^(?:(?:حسنا|نعم|طبعا|بالتاكيد|حاضر|ok|okay|yes|sure)[ ،,.!]*)*(?:تم|done|all done|completed)(?: (?:ذلك|بنجاح|الامر|الطلب|طلبك|المطلوب|successfully))*[ .!،,]*(?:\[#\d+\][ .]*)*$'
        . '|(?<!\p{L})(?:اصبح|صار|بات)ت? |(?:مغلق|مقفل|معتمد|ملغي|ملغا|محذوف|مرسل|مدفوع|منشور|موقع|مسجل|محدث|مكتمل|متاح)ه? الان(?!\p{L})/u';

    /** السائلُ يطلب فعلاً. وما يلتبس بسؤالٍ أو اسمٍ («اذكر المهام»، «حول المشروع»، «أخطر العقود») لا يُعدّ طلباً إلا بما يحسمه */
    private const ASKS_FOR_IT = '/(?:^|[.!؟?،,] ?|(?<!\p{L})(?:ثم|رجاء|الرجاء|ارجوك|فضلك|فضلا|سمحت|please|then|and|kindly) |(?<!\p{L})و)(?:'
        . '(?:ارسل|ابعث|اغلق|اقفل|اعتمد|وافق|ارفض|احذف|امسح|الغي?|ادفع|سدد|اصرف|انشئ|انشيء|اضف|ضف|عدل|حدث|جدد|انشر|وقع|اسند|عين|بلغ|ابلغ|اشعر|نبه|احجز|انقل|نفذ|رحل|فعل|عطل|اوقف|اصدر|اكمل|انهي|احفظ|اكد|افتح|اشتري?)(?:ي|ها|ه|هم|لي|لنا|له|لهم)?(?!\p{L})'
        . '|سجل (?:لي|لنا|له|ان|طلب|اجازه|حضور|ملاحظه|دفعه|مصروف|مهمه|عميل|موعد|زياره)(?!\p{L})|ذكر(?:ني|نا|ه|ها|هم)(?!\p{L})|رد علي|حول (?:ال)?(?:مبلغ|دفعه|\d)|غير (?:ال)?(?:حال|اسم|موعد|تاريخ|سعر|مسؤول)|قدم (?:ال)?(?:طلب|اقرار|عرض)|جدول (?:لي|اجتماع|زياره|مكالمه)'
        . '|' . self::DO_EN . ')'
        . '|(?<!\p{L})(?:يمكنك|ممكن|تقدر|تستطيع|اريدك|منك|ابيك|ابغاك|can you|could you|would you|want you to|need you to) (?:[\p{L}\']+ ){0,2}?'
        . '(?:[تا](?:رسل|بعث|غلق|قفل|عتمد|وافق|رفض|سجل|حذف|لغي|دفع|سدد|حول|نشئ|ضيف|عدل|غير|حدث|جدد|نشر|وقع|سند|عين|بلغ|نبه|حجز|نقل|نفذ|وقف|كمل|نهي|حفظ)(?!\p{L})|(?:ال)?' . self::ACT . '|' . self::DO_EN . ')/u';

    /**
     * ما يُبنى عليه قرار إن قيل إنه وقع: جذورُه في القول، ثم ما يقول في المقروء إنه وقع، ثم اسمُه.
     * والاسمُ وحدَه لا يقول إنه وقع: «قيد التوقيع»، ومهمةُ «إرسال العرض» المفتوحة. فلا يُعدّ إلا في قيمةِ صفٍّ حالُه تمّ.
     */
    private const WEIGHTY = [
        'أُرسل' => ['رسال|ارسل|بعث|sent|mail', 'ارسل|مرسل|بعثت|بعثنا|sent|e?mailed', 'ارسال|بعث|send'],
        'أُغلق' => ['غلاق|غلق|قفال|قفل|clos', 'اغلق|مغلق|اقفل|مقفل|مكتمل|منجز|محلول|منتهي?|closed|completed|resolved', 'اغلاق|اقفال|close'],
        'اعتُمد' => ['عتماد|عتمد|وافق|approv', 'اعتمد(?!(?:ت|نا|وا)? علي)|معتمد(?!ه? علي)|وافق|(?<!ال)موافق(?!ه)|(?<!انتظار )(?<!طلب )موافقه (?:المدير|الموارد)|approved', 'اعتماد(?! علي)|موافقه|approve|approval'],
        'رُفض' => ['رفض|reject', 'رفضت|رفضنا|مرفوض|rejected', 'رفض|reject'],
        'دُفع أو حُوّل' => ['دفع|سداد|سدد|صرف|تحويل|حول|paid|transfer|payment', 'دفعت|دفعنا|مدفوع|سدد|مسدد|صرفت|صرفنا|حولت|حولنا|محول|paid|transferred', 'دفع|سداد|صرف|تحويل|pay|payment|transfer'],
        'وُقّع' => ['توقيع|وقع|sign', 'وقع|signed', 'توقيع|sign'],
        'أُلغي أو حُذف' => ['الغاء|الغي|حذف|مسح|cancel|delet|remov', 'الغي|ملغي|ملغا|حذفت|حذفنا|محذوف|مسحت|مسحنا|cancell?ed|deleted|removed', 'الغاء|حذف|مسح|cancel|delete|remove'],
    ];

    /** أوّلُ الكلمة وآخرُها، فلا يُقرأ «موقع» في «المواقع» ولا paid في unpaid */
    private const WORD = '(?<!غير )(?<!ليس )(?<!ليست )(?<!not )(?<!not_)(?<!not yet )(?<!\p{L})[وف]?(?:ال)?(?:';

    private const ENDS = ')(?:ت|نا|وا|ا|ه|ات|ين|ون)?(?:ه|ها|هم)?(?!\p{L})';

    /** اسمُ فعلٍ لم يقع بعد */
    private const NOT_YET = '(?<!قيد )(?<!انتظار )(?<!طلب )(?<!قبل )(?<!عدم )(?<!دون )(?<!موعد )(?<!تاريخ )(?<!يلزم )(?<!يحتاج )(?<!مطلوب )(?<!حتي )(?<!لحين )';

    private const IS_DONE = 'مكتمل|منجز|منفذ|منتهي?|مؤكد|محلول|مغلق|مقفل|انجز|اكتمل|done|completed|finished|closed|resolved|posted';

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
     */
    public static function under(string $answer, string $question, array $readings): string
    {
        $say = self::claimsAnAct($answer, $question) ? [self::NOT_DONE] : [];
        $guessed = self::guessedAsMeasured($answer, $readings);
        if ($guessed !== []) $say[] = self::EXPECTED . implode('، ', array_slice($guessed, 0, self::NAMED)) . '.)';

        return $say === [] ? '' : "\n\n" . implode("\n", $say);
    }

    /** أيقول النصُّ إن شيئاً أُرسل أو أُغلق أو اعتُمد، ولا مرجعَ ولا تاريخَ يجعله خبراً مقروءاً؟ */
    public static function claimsAnAct(string $text, string $asked = ''): bool
    {
        $wanted = preg_match(self::ASKS_FOR_IT, Text::fold($asked)) === 1;
        if ($wanted && preg_match(self::AS_ASKED, Text::fold($text)) === 1) return true;

        $listed = false;
        foreach (preg_split('/\R+/u', $text) ?: [$text] as $line) {
            $cites = preg_match('/\[#\d+\]/', $line) === 1;
            // بنودٌ تحت سطرٍ ذُكر مرجعُه («أُغلق هذا الأسبوع [#1]:») تتبعه
            if (preg_match('/^\s*(?:[-*•▪–|]|\d{1,2}[.)])/u', $line) !== 1) $listed = $cites && preg_match('/:\W*$/u', $line) === 1;

            foreach (self::sentences($line) as $s) {
                if (self::says(self::ITSELF, $s)) return true;
                $read = ! $wanted && ($listed || preg_match('/\[#\d+\]/', $s) === 1 || preg_match(self::DATED, $s) === 1);
                if (! $read && self::says(self::HAPPENED, $s)) return true;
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

    /**
     * أفعالٌ قالها النصُّ واقعةً ولا يقول صفٌّ مما قُرئ له إنها وقعت، ولو ذكر مرجعاً (C-062)
     *
     * @param  list<string>  $rows  ما قُرئ صفّاً صفّاً
     * @return list<string>
     */
    public static function unfounded(string $text, array $rows): array
    {
        $out = [];
        $read = null;
        foreach (preg_split('/\R+/u', $text) ?: [$text] as $line) {
            foreach (self::sentences($line) as $s) {
                foreach (self::said(self::HAPPENED, $s) as $claim) {
                    foreach (self::WEIGHTY as $act => $words) {
                        if (isset($out[$act]) || preg_match("/{$words[0]}/u", $claim) !== 1) continue;
                        $read ??= array_map(self::plain(...), $rows);
                        if (! self::happened($read, $words)) $out[$act] = $act;
                    }
                }
            }
        }

        return array_values($out);
    }

    /** @param list<string> $rows مطويّة @param array{0: string, 1: string, 2: string} $words */
    private static function happened(array $rows, array $words): bool
    {
        [$root, $did, $name] = $words;
        $says = '/' . self::WORD . $did . self::ENDS . '|(?<!\p{L})[وف]?تمت? (?:ال)?(?:' . $name . self::ENDS . '|تنفيذ\/(?:' . $root . ')/u';
        foreach ($rows as $row) {
            if (preg_match($says, $row) === 1) return true;
            if (preg_match('/' . self::WORD . self::IS_DONE . self::ENDS . '/u', $row) === 1
                && preg_match('/' . self::NOT_YET . self::WORD . $name . self::ENDS . '/u', preg_replace('/"[^"]*":/u', '', $row) ?? $row) === 1) return true;
        }

        return false;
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

    private static function says(string $claim, string $sentence): bool
    {
        return self::said($claim, $sentence) !== [];
    }

    /** @return list<string> ما طابق ولم يُنفَ ولم يُشترط */
    private static function said(string $claim, string $sentence): array
    {
        preg_match_all($claim, $sentence, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as [$said, $at]) {
            // «…، وتم إرسال التذكير» عبارةٌ جديدةٌ لا يبلغها نفيُ ما قبلها
            $before = preg_match('/^[وف]/u', $said) === 1 ? '' : substr($sentence, 0, $at);
            if (preg_match(self::NOT_A_CLAIM, $before) !== 1) $out[] = $said;
        }

        return $out;
    }

    /** جملُ السطر مطويّة، ومرجعٌ بعد النقطة يتبع ما قبله @return list<string> */
    private static function sentences(string $line): array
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
    private static function plain(string $s): string
    {
        $s = preg_replace('/(?<!\p{L})(?:ال)?م\x{064F}?و\x{064E}?ق(?:\x{064E}?\x{0651}\x{064E}?ع[ةه]?|عة)(?!\p{L})/u', 'signed', $s) ?? $s;
        $s = preg_replace('/[\x{064B}-\x{064E}\x{0650}-\x{0652}\x{0640}]/u', '', $s) ?? $s;

        return Text::fold(preg_replace(self::PASSIVE, '$1تم تنفيذ/$2', $s) ?? $s);
    }
}
