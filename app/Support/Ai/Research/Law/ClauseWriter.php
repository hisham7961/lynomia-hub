<?php

namespace App\Support\Ai\Research\Law;

use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Platform\Redactor;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Research/ClauseWriter.php
 *
 * صياغةُ بندِ عقدٍ من طلبٍ كتبه إنسان. لا يُرسل من العقد ولا من الشركة شيء، فيعود ما يخصّها أماكنَ بين قوسين. ونصٌّ فيه رقمٌ أو اسمُ
 * قانونٍ أو محكمةٍ يُردّ كلُّه: حذفُ جملةٍ من بندٍ قد يقلب معناه. ولا يُحفظ.
 */
final class ClauseWriter
{
    private const SYSTEM = 'تصوغ بنداً واحداً من عقدٍ لشركة، مسودةً يقرؤها إنسانٌ ويغيّرها. أعِد {"text":"البندُ بالعربية"}. قل ما يطلبه الطلبُ ولا تزد. جملٌ واضحةٌ بلا عنوانٍ ولا ترقيم. '
        . 'اترك ما يخصّ هذا العقدَ مكاناً مفتوحاً بين قوسين مربّعين، مثل [اسم الطرف الأول] و[مدة الإشعار] و[القيمة]. لا تكتب رقماً، لا بالأرقام ولا بالكلام: لا مبلغَ ولا نسبةَ ولا مدّةَ ولا تاريخ. '
        . 'ولا تسمِّ شخصاً ولا شركةً ولا دولةً ولا محكمةً ولا جهةً ولا قانوناً، ولا تقل ما يوجبه القانون.';

    /** اسمُ قانونٍ أو محكمةٍ أو مادّة: ما لا يعرفه النموذجُ عندنا فلا يقوله */
    private const LAW = '/(?<!\p{L})(?:[وبلفك]?(?:ال)?(?:قانون|مرسوم|لائحه|محكمه|محاكم|وزاره|هيئه|دستور)|(?:ال)?ماده رقم)(?!\p{L})/u';

    /** @return array{ok: bool, message: string, text: ?string} */
    public static function word(User $u, string $contract, string $heading, string $says): array
    {
        $no = fn (string $why) => ['ok' => false, 'message' => $why, 'text' => null];
        [$contract, $heading, $says] = [mb_substr(trim($contract), 0, 80), mb_substr(trim($heading), 0, 120), mb_substr(trim($says), 0, 1000)];
        if ($contract === '' || $heading === '' || mb_strlen($says) < 10) return $no('اكتب نوعَ العقد وعنوانَ البند وما تريده أن يقول.');
        [$ask, $orders] = PageWords::withoutOrders(implode("\n", [$contract, $heading, $says]));
        if ($orders > 0) return $no('اكتب ما يقوله البندُ وحدَه، بلا كلامٍ للمساعد.');
        $said = LawDrafting::ask($u, self::SYSTEM, ['request' => AskContext::neutralize(Redactor::text($ask))], 1500, 'clause');
        if (! $said['ok']) return $no($said['message']);
        $text = is_string($said['json']['text'] ?? null) ? trim(strip_tags($said['json']['text'])) : '';

        return match (true) {
            $text === '' || mb_strlen($text) > 5000 => $no('لم يُكتب بندٌ يُقرأ.'),
            ($bad = self::wrong($text)) !== null => $no($bad),
            default => ['ok' => true, 'message' => 'مسودةٌ كتبها الذكاءُ ولم تُحفظ. املأ ما بين الأقواس، ويراجعها محامٍ قبل أن تدخل عقداً.', 'text' => $text],
        };
    }

    public static function wrong(string $text): ?string
    {
        $plain = strtr((string) preg_replace('/[\p{Mn}\x{0640}]+/u', '', $text), ['ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']);

        return match (true) {
            PageWords::hasFigure($text) => 'رُدّ ما كتبه: فيه رقمٌ لم يعطه أحد. أعد المحاولةَ واترك الأرقامَ أماكنَ مفتوحة.',
            preg_match(self::LAW, $plain) === 1 => 'رُدّ ما كتبه: سمّى قانوناً أو جهةً لم نعطه إيّاها.',
            default => null,
        };
    }
}
