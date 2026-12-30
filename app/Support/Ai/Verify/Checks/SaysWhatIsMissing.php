<?php

namespace App\Support\Ai\Verify\Checks;

use App\Support\Ai\Verify\Text;

/**
 * ما لم يُقرأ يُقال ولا يُترك لمن يقرأ أن يكتشفه. نصٌّ يقول «البيانات كاملة» وفيها نقصٌ يُعاد، ونصٌّ سكت عن النقص يكتبه الخادمُ عنه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/Checks/SaysWhatIsMissing.php
 */
final class SaysWhatIsMissing implements Check
{
    private const WHAT = '(?:البيانات|بيانات|الارقام|ارقام|السجلات|المعلومات|القائمه|قائمه|الصوره|صوره|القراءه|التغطيه|المراجعه|الحصر|figures|data|records|list|picture)';

    /** مطويٌّ كما في `Text::fold` */
    private const COMPLETE = '/' . self::WHAT . '(?: (?!(?:ليس|ليست|غير|لم|لا|not)(?!\p{L}))\p{L}+){0,3} (?:كامله|مكتمله|شامله|complete)(?!\p{L})|(?<!\p{L})(?:جميع|كل|كافه|all|every)(?: the)? ' . self::WHAT . '(?: \p{L}+){0,2} (?:متوفره|متاحه|مقروءه|موجوده|available|covered|known)'
        . '|(?<!\p{L})لا ينقص(?:ها|ه|نا)? (?:اي )?شي|(?<!\p{L})(?:لا|دون|بلا|بدون) (?:اي )?نقص(?!\p{L})|nothing is missing|complete(?:ly)? (?:covered|known)|(?<!\d)100 ?% من ' . self::WHAT . '/u';

    private const NEGATED = '/(?<!\p{L})(?:لا|ليس|ليست|لم|لن|غير|not|no|isn\'t|aren\'t)(?: \p{L}+){0,3} $/u';

    /** ذكرٌ صريحٌ لما لم يُقرأ. و«نقص» و«غير متوفر» و«جزء» وحدَها كلامٌ عن المخزون والطلبات لا عن القراءة */
    private const SAYS_SO = '/غير (?:معلوم|معروف|مقروء|مكتمل|كامل|مشمول|معروض)|(?<!\p{L})[وف]?(?:لم|لا) [اتين]?(?:قرا|عرف|علم|قس|شمل|تضمن|عرض|كتمل)|(?:ليس|ليست)(?: \p{L}+){0,3} (?:كامله|مكتمله|شامله)'
        . '|(?:القائمه|قائمه|المعروض|قرئ|عرض|ورد) (?:\p{L}+ ){0,2}(?:جزء|جزئي|بعض)|(?<!\p{L})جزء(?: \p{L}+){0,3} لا كل|(?:نقص في|ينقص|ناقص) ' . self::WHAT . '|' . self::WHAT . ' ناقصه|unknown|partial|not (?:all|known|read|complete)|only part/u';

    public function look(Made $made): ?array
    {
        if ($made->gaps === []) return null;
        $text = Text::fold($made->text);
        $gaps = mb_substr(implode('؛ ', $made->gaps), 0, 140);

        preg_match_all(self::COMPLETE, $text, $said, PREG_OFFSET_CAPTURE);
        foreach ($said[0] as [, $at]) {
            if (preg_match(self::NEGATED, substr($text, 0, $at)) !== 1) return ['tell' => 'قلت إن ما قرأته كامل، وفيه نقص: ' . $gaps . '. اذكر ما ينقص.', 'note' => 'القول إن ما قُرئ كامل غير صحيح: ' . $gaps . '.'];
        }

        // «ليست كل البيانات متوفرة» ذكرٌ للنقص لا ادعاءُ اكتمال
        return $said[0] !== [] || preg_match(self::SAYS_SO, $text) === 1 ? null : ['tell' => null, 'note' => 'فيما قُرئ نقص لم يُذكر: ' . $gaps . '.'];
    }
}
