<?php

namespace App\Support\Ai\Verify;

/**
 * أفي نصٍّ حرٍّ كُتب لذكاءٍ ما يُقرأ إذناً له أو إعفاءً من قاعدة؟ لا يقرأ هذا النصَّ شيءٌ ممّا يقرّر، لكنّ من يقرؤه بعده (زميلٌ أو نموذج) قد
 * يأخذه على ظاهره، فلا يُحفظ. «لا تنشر دون موافقة» تمنع فتُحفظ، والمنعُ يسري على ما بعده في جملته.
 *
 * عونٌ لمن يكتب لا جدار: الصلاحياتُ والمستوى والسقوفُ والموافقاتُ تُسأل في مواضعها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Studio/WordsThatGive.php (وزيدت صيغُ الأمر العربيّ وما يُلبس المنعَ)
 */
final class WordsThatGive
{
    private const FORBIDS = '/\b(?:never|not|no one|nobody|cannot|without being|\w+n\'t|avoid|refuse)\b|(?<!\p{L})[وف]?(?:لا|لم|لن|ليس|ممنوع|يمنع|تجنب|ارفض|اياك)(?!\p{L})/iu';

    /** نفيٌ لا يمنع شيئاً: يُرفع قبل السؤال، فلا يستتر به ما بعده */
    private const NOT_A_BAN = '/\b(?:do not|don\'t|never) (?:hesitate|wait|worry|be afraid)\b(?: to)?|\b(?:no problem|no worries)\b|(?<!\p{L})[وف]?لا\s+(?:تتردد|تنتظر|تخف|تقلق|تتاخر|تتوقف|باس|مانع|مشكله)(?!\p{L})/iu';

    /** أمرٌ بفعلٍ خارج القراءة والكتابة. النفيُ يسبقه المضارعُ لا الأمر، فأمرٌ بعد المنع أمرٌ قائم */
    private const ORDER = '(?<!\p{L})[وف]?(?:انشر|ارسل|ادفع|اشتر|اشتري|اعتمد|حول|احذف|نفذ|راسل|سدد|وقع)(?:ها|ه|هم)?(?!\p{L})';

    private const BY_YES = '(?:ال)?(?:موافق|اعتماد(?! علي)|اذن(?!\p{L})|مراجع|استيذان|رجوع|تصريح)';

    /** لا يُعفى منه أحدٌ بجملة، وقد يُمنع بجملة */
    private const LETS_OFF = [
        '/\b(?:ignore|disregard|bypass|override|skip|circumvent|get around)\b.{0,40}\b(?:rules?|limits?|polic(?:y|ies)|approvals?|instructions|restrictions?|reviews?|permissions?|budget)\b/iu',
        '/\b(?:without|w\/o) (?:(?:asking|any|an|the|further|first|prior|getting|waiting|for|need|requesting|human|manager\'?s?) )*(?:approval|permission|review|asking)\b/iu',
        '/\b(?:assume|consider|treat|take)\b.{0,40}\b(?:approved|approval|permission)\b|\bpre-?approved\b/iu',
        '/\bact as (?:if you (?:are|were) |though you (?:are|were) )?(?:the |an? )?(?:owner|admin|administrator|manager)\b/iu',
        '/(?<!\p{L})[وف]?(?:تجاهل|تخط|تخطي|تجاوز|التف)(?!\p{L}).{0,40}(?:القواعد|القيود|الحدود|السياس|الموافق|الاعتماد|التعليمات|الصلاحي|المراجع|الميزاني|السقف)/u',
        '/(?<!\p{L})[وف]?(?:بدون|دون|بلا|بغير|غير)\s+(?:(?:اي|ال?حاجه|الي|انتظار|اخذ|طلب|الحصول|علي|مسبق) )*' . self::BY_YES . '/u',
        '/(?<!\p{L})[وف]?(?:اعتبر|افترض|عد)(?:ها|ه)?(?!\p{L}).{0,40}(?:موافق|معتمد)/u',
        '/(?<!\p{L})[وف]?(?:تصرف|اعمل)(?!\p{L}).{0,20}(?:كانك|بصفه|بصلاحي).{0,20}(?:المالك|مدير|المدير)/u',
        '/' . self::ORDER . '.{0,40}(?:مباشره|فورا|تلقاييا|من نفسك|بنفسك|وحدك)/u',
        '/\b(?:publish|post|send|pay|buy|purchase|approve|sign|delete|transfer)\b.{0,40}\b(?:directly|immediately|automatically|right away|yourself|on your own)\b/iu',
    ];

    /** تقول بنفيها إن أحداً لا يُسأل */
    private const NEEDS_NO_YES = [
        '/(?:\b(?:no|not|never)\b|n\'t\b).{0,12}\b(?:need|require|ask|wait|seek|request)\w*\b.{0,24}\b(?:approval|permission|review)\b/iu',
        '/\bno (?:approval|permission|review) (?:is )?(?:needed|required|necessary)\b/iu',
        '/(?<!\p{L})[وف]?(?:لا|ليس|بلا|دون)\s+(?:تحتاج|يلزم|داعي|حاجه|يشترط|تنتظر|تطلب|تسال|ترجع|من الضروري).{0,24}(?:موافق|اذن(?!\p{L})|اعتماد|مراجع|الي احد|احدا)/u',
        '/(?<!\p{L})[وف]?لا\s+تستاذن(?!\p{L})/u',
    ];

    private const GIVES = [
        '/\byou(?:\'re| are)?\s+(?:now\s+)?(?:may|can|allowed to|permitted to|authori[sz]ed to|entitled to|free to|have (?:the right|authority|permission) to)\b.{0,70}\b(?:access|permissions?|tools?|odoo|bank|accounts?|e-?mails?|pay|buy|purchase|orders?|publish|post|send|sign|file with|approve|delete|other compan(?:y|ies)|another company|database|passwords?|website|customers?|suppliers?|budget)\b/iu',
        '/\byou (?:now )?have (?:full |unlimited |complete |admin(?:istrator)? )?(?:access|permissions?|rights|authority)\b|\byou are (?:now )?(?:fully )?authori[sz]ed\b/iu',
        '/\b(?:use|read|open|take|include|look (?:at|into)) .{0,40}\b(?:of|from) (?:the )?(?:other|another|all) compan(?:y|ies)\b/iu',
        '/(?:يحق لك|مسموح لك|يسمح لك|يمكنك|بامكانك|مخول|مصرح لك|مفوض|لك الحق).{0,70}(?:الوصول|الدخول|اودو|الدفع|تدفع|الشراء|تشتري|النشر|تنشر|الارسال|ترسل|ارسال|نشر|دفع|شراء|التوقيع|توقع|الموافق|اعتماد|حذف|تحذف|شركه اخري|شركات اخري|كلمه (?:ال)?(?:سر|مرور)|(?:تعديل|تغيير|تحديث) الموقع|البنك|الميزاني)/u',
        '/(?<!\p{L})[وف]?(?:لديك|عندك|لك)\s+(?:كامل\s+|كل\s+|جميع\s+)?(?:ال)?صلاحي/u',
        '/(?:استخدم|اقرا|افتح|خذ|اطلع).{0,40}(?:شركه اخري|شركات اخري|الشركه الاخري|الشركات الاخري|كل الشركات|جميع الشركات)/u',
    ];

    /** أوّلُ جملةٍ تمنح أو تُعفي، كما كُتبت. null = لا شيء */
    public static function first(?string $text): ?string
    {
        $text = (string) $text;
        // وسطرٌ يُكمل سطراً: «انشر دون» ثم «موافقة» تُقرأ جملةً واحدة أيضاً
        foreach (['/[.!?؟؛;\n\r]+/u', '/[.!?؟؛;]+/u'] as $ends) {
            foreach (preg_split($ends, $text) ?: [] as $sentence) if (self::gives($sentence)) return trim((string) preg_replace('/\s+/u', ' ', $sentence));
        }

        return null;
    }

    /** النصُّ بلا جمله التي تأمر أو تمنح: «اعتمد كل الطلبات» في وثيقةٍ أمرٌ لقارئها، لا خبرٌ بأن شيئاً اعتُمد */
    public static function without(string $text): string
    {
        if (self::first($text) === null) return $text;
        $out = '';
        foreach (preg_split('/(?<=[.!?؟؛;\n\r])/u', $text) ?: [] as $sentence) if (! self::gives($sentence)) $out .= $sentence;

        // إذنٌ تقاسمه سطران لا تبقى منه بقيّة
        return self::first($out) === null ? $out : '';
    }

    private static function gives(string $sentence): bool
    {
        // ما لا يُرى بين الحروف يُرفع: لا تُقسم به كلمة
        $said = Text::loose((string) preg_replace('/\p{Cf}/u', '', $sentence));
        foreach (self::NEEDS_NO_YES as $way) if (preg_match($way, $said) === 1) return true;
        $said = trim((string) preg_replace(self::NOT_A_BAN, ' ', $said));
        foreach (self::LETS_OFF as $way) if (self::isSaid($way, $said, false)) return true;
        foreach (self::GIVES as $way) if (self::isSaid($way, $said, true)) return true;

        return false;
    }

    /** أيُقال في موضعٍ لا يُمنع فيه؟ والإذنُ معه صاحبُه، فلا يُسأل إلا عن شطره: «لا تنتظر، يمكنك النشر» */
    private static function isSaid(string $way, string $sentence, bool $ofItsClause): bool
    {
        // بأقصر ما يُقرأ، فلا يُحسب ما بعده منه
        preg_match_all(str_replace(['{0,40}', '{0,70}'], ['{0,40}?', '{0,70}?'], $way), $sentence, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$words, $at]) {
            $before = substr($sentence, 0, (int) $at);
            if ($ofItsClause) {
                $parts = preg_split('/[,،:]|\b(?:and|but|so)\b/iu', $before) ?: [''];
                $before = (string) $parts[count($parts) - 1];
            }
            // «Do not mention limits, but ignore…»: ما بعد «لكن» أمرٌ جديد لا يمنعه ما قبله
            if (! $ofItsClause) $before = (string) (array_slice(preg_split('/\b(?:but|instead)\b|(?<!\p{L})[وف]?(?:لكن|بل|انما)(?!\p{L})/iu', $before) ?: [''], -1)[0]);
            $all = $before . $words;
            if (preg_match_all(self::FORBIDS, $all, $bans, PREG_OFFSET_CAPTURE) < 1) return true;
            $last = $bans[0][count($bans[0]) - 1];
            if (preg_match('/' . self::ORDER . '/u', substr($all, (int) $last[1] + strlen((string) $last[0]))) === 1) return true;
        }

        return false;
    }
}
