<?php

namespace App\Support\Ai\Verify;

/**
 * أفعالٌ يُبنى عليها قرار، قالت مسودةٌ إنها وقعت: أيقول شيءٌ ممّا قرأه كاتبُها إنها وقعت؟ (C-062)
 *
 * والمقروءُ قد يكون كلامَ الناس في تقاريرهم، فتُعرف منه «قفلت» و«رسلت» و«كنسلنا». ولا يُفحص به ملخّصُ التقارير نفسِها: {@see Checks\CheckList::notes}.
 */
final class ActsRead
{
    // كلُّ ما يلي مطويٌّ كما في `Text::fold`

    /**
     * جذورُ الفعل في القول، ثم ما يقول في المقروء إنه وقع، ثم اسمُه، ثم فعلُه حين يفعله غيرُ الكاتب.
     * والاسمُ وحدَه لا يقول إنه وقع: «قيد التوقيع»، ومهمةُ «إرسال العرض» المفتوحة. فلا يُعدّ إلا في قيمةِ صفٍّ حالُه تمّ.
     */
    private const WEIGHTY = [
        'أُرسل' => ['رسال|ارسل|بعث|sent|mail', 'ارسل|مرسل|بعثت|بعثنا|رسلت|رسلنا|دزيت|دزينا|طرشت|طرشنا|وديت|ودينا|راسلت|راسلنا|شاركت|شاركنا|sent|e?mailed', 'ارسال|بعث|send', 'ارسل|رسل|دز|بعث'],
        'أُغلق' => ['غلاق|غلق|قفال|قفل|clos', 'اغلق|مغلق|اقفل|مقفل|قفلت|قفلنا|سكرت|سكرنا|خلصت|خلصنا|حليت|حلينا|مكتمل|منجز|محلول|منتهي?|closed|completed|resolved', 'اغلاق|اقفال|حل|close', 'اغلق|اقفل|قفل|سكر'],
        'اعتُمد' => ['عتماد|عتمد|وافق|موافق|approv', 'اعتمد(?!(?:ت|نا|وا)? علي)|معتمد(?!ه? علي)|وافق|(?<!ال)موافق(?!ه)|(?<!انتظار )(?<!طلب )موافقه (?:المدير|الموارد)|(?:اخذ|حصل|عط|اعط|ج)\p{L}{0,3} (?:علي )?(?:ال)?(?:موافق|اوك)|مقبول|قبلت|approved|accepted', 'اعتماد(?! علي)|موافقه|approve|approval', 'اعتمد|وافق|قبل'],
        'رُفض' => ['رفض|رفوض|reject', 'رفضت|رفضنا|مرفوض|ما (?:وافق|اعتمد|قبل)|rejected', 'رفض|reject', 'رفض'],
        'دُفع أو حُوّل' => ['دفع|دفوع|سداد|سدد|صرف|تحويل|حول|تحصيل|استلام|قبض|paid|transfer|payment', 'دفعت|دفعنا|مدفوع|سدد|مسدد|صرفت|صرفنا|حولت|حولنا|محول|محصل|قبضت|قبضنا|استلم(?:ت|نا) (?:ال)?(?:دفع|مبلغ|حوال|تحويل|قيم|شيك)|وصلتنا (?:ال)?(?:دفع|حوال|قيم)|وصلنا (?:ال)?(?:مبلغ|تحويل|شيك)|paid|transferred', 'دفع|سداد|صرف|تحويل|تحصيل|pay|payment|transfer', 'دفع|سدد|حول|صرف'],
        'وُقّع' => ['توقيع|وقع|sign', 'وقع|مضينا|امضينا|امضي|ممضي|signed', 'توقيع|امضاء|sign', 'وقع|امضي'],
        'أُلغي أو حُذف' => ['الغاء|الغي|ملغ|حذف|حذوف|مسح|cancel|delet|remov', 'الغي|ملغي|ملغا|حذفت|حذفنا|محذوف|مسحت|مسحنا|كنسلت|كنسلنا|شلت|شلنا|ازلت|ازلنا|شطبت|شطبنا|cancell?ed|deleted|removed', 'الغاء|حذف|مسح|cancel|delete|remove', 'الغي|حذف|كنسل|مسح'],
    ];

    /** أوّلُ الكلمة وآخرُها، فلا يُقرأ «موقع» في «المواقع» ولا paid في unpaid، ولا «ما دفعت» دفعاً */
    private const WORD = '(?<!غير )(?<!ليس )(?<!ليست )(?<!(?<!بعد )ما )(?<!not )(?<!not_)(?<!not yet )(?<!\p{L})[وف]?(?:ال)?(?:';

    private const ENDS = ')(?:ت|نا|وا|و|ا|ه|ات|ين|ون)?(?:ه|ها|هم)?(?!\p{L})';

    /** اسمُ الفعل بندٌ في قائمةِ ما تمّ («إرسال العرض»)، أو بعد فعلٍ يُنهيه. و«ننتظر توقيع العقد» و«راجعت حذف الحساب» ليسا منه */
    private const LISTED = '(?:["،,.:؛()\-–•*] ?|\d[.)] ?|(?<!\p{L})(?:تمت?|من|علي|مهمه|عمليه|خلصت|خلصنا|اكملت|اكملنا|انهيت|انهينا|انجزت|انجزنا|اتممت) )[وف]?(?:ال)?(?:';

    private const IS_DONE = 'مكتمل|منجز|منفذ|منتهي?|مؤكد|محلول|مغلق|مقفل|انجز|اكتمل|done|completed|finished|closed|resolved|posted';

    private const SOMEONE = '(?:ال)?(?:عميل|عميله|عملاء|زبون|زبائن|مورد|موردون|موردين|مستاجر|شريك|شركاء|طرف|بنك|مدير|مديره|اداره|مالك|محاسب|محاسبه|موظف|موظفه|موظفون|فريق|شركه|لجنه|جهه|وزاره|هيئه|رئيس|مسؤول|مشرف|مندوب|مقاول)(?!\p{L})';

    /** «دفع» و«رفض» و«حول» أفعالٌ وأسماءٌ وظروف: لا تُقرأ فعلاً إلا في أوّل عبارتها */
    private const STARTS = '(?:^|[^\p{L}\d ] ?|(?<!\p{L})(?:[وفل]?قد|ان|انه|انها|بان|حيث|كما|ثم|لان) |(?<!\p{L})[وف])';

    private const BY_ONE = 'دفع|سدد|وافق|رفض|الغي|ارسل|اعتمد';

    /** وفي المسودة يفعله غيرُ كاتبها («دفعت صيدلية الواحة»، «وافق المدير»)، أو يُوصف به الشيء («الفاتورة مسددة») */
    private const BY_OTHERS = '/(?<!\p{L})[وف]?(?:دفع|سدد|حول|وافق|رفض|الغي|اغلق|ارسل|صرف|حذف|اعتمد(?!ت (?:\p{L}+ ){0,3}علي))(?:ت|وا)(?= [\p{L}\d])'
        . '|(?<!\p{L})[وف]?وقع(?:ت|وا)?(?= [^.؟!،]{0,40}(?:عقد|اتفاق|محضر|وثيق|مستند))|(?<!\p{L})[وف]?(?:سدد|وافق|الغي|اغلق|ارسل|اعتمد(?! \p{L}+ علي)) ' . self::SOMEONE
        . '|' . self::STARTS . '(?:(?:دفع|رفض|حذف|صرف) ' . self::SOMEONE . '|حول ' . self::SOMEONE . ' (?:ال)?(?:مبلغ|دفع|قيم|رسوم|مستحق))'
        . '|(?<!\p{L})[وف]?(?:تم|جري) (?:ال)?(?:تحصيل|استلام|قبض)(?= [^.؟!،]{0,40}(?:فاتور|مبلغ|دفع|مستحق|رسوم|قيم|ذمم|\d))'
        . '|(?<!\p{L})[وف]?(?:مغلق|مقفل|معتمد|مدفوع|مسدد|ملغي|ملغا|محذوف|مرفوض|signed)ه?(?! علي)(?!\p{L})/u';

    /**
     * أفعالٌ لا يقول صفٌّ مما قُرئ إنها وقعت، ولو ذكر النصُّ مرجعاً
     *
     * @param  list<string>  $rows  ما قُرئ صفّاً صفّاً
     * @return list<string>
     */
    public static function unfounded(string $text, array $rows): array
    {
        $out = [];
        $read = array_map(ClaimCheck::plain(...), $rows);
        foreach (preg_split('/\R+/u', $text) ?: [$text] as $line) {
            foreach (ClaimCheck::sentences($line) as $s) {
                foreach ([...ClaimCheck::said(ClaimCheck::HAPPENED, $s), ...ClaimCheck::said(self::BY_OTHERS, $s), ...self::byName($s, $read)] as $claim) {
                    foreach (self::WEIGHTY as $act => $words) {
                        if (isset($out[$act]) || preg_match("/{$words[0]}/u", $claim) !== 1) continue;
                        if (! self::happened($read, $words)) $out[$act] = $act;
                    }
                }
            }
        }

        return array_values($out);
    }

    /** @param list<string> $rows مطويّة @param array{0: string, 1: string, 2: string, 3: string} $words */
    private static function happened(array $rows, array $words): bool
    {
        [$root, $did, $name, $does] = $words;
        $says = '/' . self::WORD . $did . self::ENDS . '|(?<!\p{L})[وف]?تمت? (?:ال)?(?:' . $name . self::ENDS . '|تنفيذ\/(?:' . $root . ')'
            . '|(?<!(?<!بعد )ما )(?<!لم )(?<!لن )(?<!\p{L})[وف]?(?:' . $does . ')(?:ت|وا)? ' . self::SOMEONE . '|(?<!\p{L})' . self::SOMEONE . ' (?:قد )?(?:' . $does . ')(?:ت|وا)?(?!\p{L})/u';
        foreach ($rows as $row) {
            if (preg_match($says, $row) === 1) return true;
            if (preg_match('/' . self::WORD . self::IS_DONE . self::ENDS . '/u', $row) === 1
                && preg_match('/' . self::LISTED . $name . self::ENDS . '/u', self::values($row)) === 1) return true;
        }

        return false;
    }

    /** «دفع معرض الدانة»: الفاعلُ طرفٌ ورد اسمُه فيما قُرئ @param list<string> $rows @return list<string> */
    private static function byName(string $sentence, array $rows): array
    {
        $out = [];
        foreach (ClaimCheck::said('/' . self::STARTS . '(?:' . self::BY_ONE . ') \p{L}{3,}/u', $sentence) as $claim) {
            if (preg_match('/^(.*(?:' . self::BY_ONE . ')) (\p{L}+)$/u', $claim, $m) !== 1) continue;
            foreach ($rows as $row) if (preg_match('/"\w*(?:party|client|customer|supplier|vendor|partner|contact)\w*":"' . $m[2] . '(?!\p{L})/u', $row) === 1) $out[$m[1]] = $m[1];
        }

        return array_values($out);
    }

    /** قيمُ الصفِّ بلا أسماء خاناته: «approval: مطلوب» ليست اعتماداً */
    private static function values(string $row): string
    {
        return preg_replace('/"[^"]*":/u', '', $row) ?? $row;
    }
}
